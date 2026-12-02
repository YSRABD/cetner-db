<?php

namespace Tests\Feature\Audit;

use App\Modules\Audit\Support\AuditSeals;
use App\Modules\Audit\Support\DatabaseRoles;
use App\Modules\Identity\Enums\StaffRole;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** D-057: the running application's own role reads and writes rows, and nothing more. */
class DatabaseRolesTest extends TestCase
{
    private const ROLE = 'hr_app_test';

    protected function setUp(): void
    {
        parent::setUp();

        DatabaseRoles::grant(self::ROLE, 'a-test-password');
    }

    public function test_the_role_cannot_change_the_schema_or_the_history(): void
    {
        $file = $this->employeeFile();
        DB::statement('SET LOCAL ROLE '.self::ROLE);

        foreach ([
            'DELETE FROM audit_events',
            'UPDATE audit_events SET event = event',
            'TRUNCATE audit_events',
            'UPDATE employee_change_items SET field = field',
            'DELETE FROM audit_seal_items',
            'UPDATE audit_seals SET hash = hash',
            "DELETE FROM employees WHERE id = '{$file->id}'",
            'DELETE FROM employee_change_sets',
            'ALTER TABLE employees DISABLE TRIGGER employees_identity_locked',
            'ALTER TABLE audit_events DISABLE TRIGGER audit_events_append_only',
            'DROP TABLE audit_events',
            'CREATE TABLE stolen (id int)',
            'SELECT * FROM migrations',
        ] as $sql) {
            $this->assertTrue($this->refused($sql), "the role was allowed: {$sql}");
        }

        // What it needs: reading, adding, changing the rows that change, deleting what is deleted.
        foreach ([
            'SELECT count(*) FROM employees',
            "UPDATE employees SET phone = '0991111111' WHERE id = '{$file->id}'",
            'DELETE FROM holidays WHERE false',
            'DELETE FROM personal_access_tokens WHERE false',
        ] as $sql) {
            $this->assertFalse($this->refused($sql), "the role was refused: {$sql}");
        }
    }

    public function test_the_application_works_under_the_role(): void
    {
        Storage::fake('documents');
        $admin = $this->admin();
        $supervisor = $this->staffUser(StaffRole::Supervisor);
        DB::statement('SET LOCAL ROLE '.self::ROLE);

        // An addition waits, is approved, is changed; a record; a document; the log and the notices.
        $set = $this->actingAsStaff($supervisor)->postJson(self::API.'/employees', ['values' => [
            'personal_number' => '6001', 'national_number' => '06001000001', 'first_name' => 'سامر', 'father_name' => 'خالد', 'family_name' => 'العلي',
        ]])->assertCreated()->json('data');
        $this->actingAsStaff($admin)->postJson(self::API."/employee-changes/{$set['id']}/approve")->assertOk();
        $id = $set['employee']['id'];
        $this->patchJson(self::API."/employees/{$id}", ['values' => ['phone' => '0992222222']])->assertCreated();
        $this->postJson(self::API.'/records/debts', ['employee_id' => $id, 'values' => ['amount' => 100]])->assertCreated();
        $this->getJson(self::API.'/audit-events')->assertOk();
        $this->getJson(self::API.'/badges')->assertOk();
        $this->getJson(self::API."/employees/{$id}")->assertOk()->assertJsonPath('data.fields.phone.value', '0992222222');
        $this->postJson(self::API.'/auth/logout')->assertOk();

        // The scheduler's sealing and check run as the application too.
        $this->assertSame(1, AuditSeals::seal());
        $this->assertSame([], AuditSeals::verify()['broken']);

        $this->assertSame(self::ROLE, DB::selectOne('SELECT current_user AS u')->u);
    }

    public function test_every_guarded_table_is_listed(): void
    {
        // A table whose trigger refuses DELETE is one the role must not delete from either.
        $guarded = DB::table('pg_trigger AS t')->join('pg_class AS c', 'c.oid', '=', 't.tgrelid')
            ->whereRaw('NOT t.tgisinternal AND (t.tgtype & 8) <> 0')->distinct()->pluck('c.relname')->all();

        $this->assertSame([], array_values(array_diff($guarded, DatabaseRoles::APPEND_ONLY, DatabaseRoles::NO_DELETE)));
    }

    private function refused(string $sql): bool
    {
        try {
            DB::transaction(fn () => DB::statement($sql));

            return false;
        } catch (QueryException $e) {
            return in_array($e->getCode(), ['42501', '42P01'], true) || str_contains($e->getMessage(), 'must be owner') || str_contains($e->getMessage(), 'permission denied');
        }
    }
}
