<?php

namespace Tests\Feature\Identity;

use App\Modules\Employees\Models\Employee;
use App\Modules\Identity\Enums\StaffRole;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Notifications\Notifications\ContractEndingSoon;
use App\Support\BusinessDay;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * D-058 (owner, 2 Dec): central and branch data entry; a branch user sees one unit's files; each data entry role
 * hides what the administrator says.
 */
class DataAccessTest extends TestCase
{
    private int $top;

    private int $branchA;

    private int $underA;

    private int $branchB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsStaff($this->admin());
        $this->top = $this->unit('القيادة العامة');
        $this->branchA = $this->unit('مديرية العمليات', $this->top);
        $this->underA = $this->unit('قسم التخطيط', $this->branchA);
        $this->branchB = $this->unit('مديرية الإدارة', $this->top);
    }

    private function unit(string $name, ?int $parent = null): int
    {
        return $this->postJson(self::API.'/settings/org-units', ['name_ar' => $name, 'parent_id' => $parent])->assertCreated()->json('data.id');
    }

    private function branchUser(int $unit): StaffUser
    {
        $user = $this->staffUser(StaffRole::BranchDataEntry);
        $user->forceFill(['unit_id' => $unit])->save();

        return $user->refresh();
    }

    public function test_the_administrator_sets_a_branch_users_unit_and_what_a_role_cannot_see(): void
    {
        $admin = $this->admin();
        $this->actingAsStaff($admin);
        $new = ['username' => 'branch.one', 'first_name' => 'سامي', 'last_name' => 'الأحمد', 'personal_number' => '90001',
            'password' => 'Strong#Pass2026', 'password_confirmation' => 'Strong#Pass2026', 'role' => 'branch_data_entry'];

        // A branch user needs a unit; the other roles take none.
        $this->postJson(self::API.'/new', $new)->assertUnprocessable()->assertJsonPath('errors.unit_id.0', __('identity.unit_required'));
        $this->postJson(self::API.'/new', ['role' => 'supervisor', 'unit_id' => $this->branchA] + $new)->assertUnprocessable()
            ->assertJsonPath('errors.unit_id.0', __('identity.unit_only_for_branch'));
        $id = $this->postJson(self::API.'/new', ['unit_id' => $this->branchA] + $new)->assertCreated()
            ->assertJsonPath('data.unit.id', $this->branchA)
            ->assertJsonPath('data.data_access.scoped', true)
            ->json('data.id');

        $this->putJson(self::API."/users/{$id}/unit", ['unit_id' => $this->branchB])->assertOk()->assertJsonPath('data.unit.id', $this->branchB);
        $this->assertDatabaseHas('audit_events', ['event' => 'access.unit_changed', 'category' => 'security']);
        $this->putJson(self::API.'/users/'.$this->staffUser()->id.'/unit', ['unit_id' => $this->branchB])->assertUnprocessable();
        // Changing the role away from branch clears the unit.
        $this->putJson(self::API."/users/{$id}/role", ['role' => 'data_entry'])->assertOk()->assertJsonPath('data.unit', null);

        // What a data entry role cannot see: never who the file is about; only the two data entry roles.
        $visibility = ['hidden_fields' => ['national_number', 'base_salary'], 'hidden_registers' => ['debts'], 'hidden_documents' => ['cv']];
        $this->putJson(self::API.'/roles/branch_data_entry/visibility', $visibility)->assertOk()
            ->assertJsonPath('data.visibility.hidden_fields', ['base_salary', 'national_number'])
            ->assertJsonPath('data.visibility.hidden_registers', ['debts']);
        $this->putJson(self::API.'/roles/data_entry/visibility', ['hidden_fields' => ['first_name']] + $visibility)->assertUnprocessable()
            ->assertJsonPath('errors.hidden_fields.0', __('identity.never_hidden', ['field' => 'الاسم']));
        $this->putJson(self::API.'/roles/supervisor/visibility', $visibility)->assertUnprocessable()->assertJsonValidationErrors('role');
        $this->putJson(self::API.'/roles/data_entry/visibility', ['hidden_fields' => ['no_such_field'], 'hidden_registers' => [], 'hidden_documents' => []])
            ->assertUnprocessable()->assertJsonValidationErrors('hidden_fields.0');
        $this->assertDatabaseHas('audit_events', ['event' => 'access.role_visibility_changed']);

        $this->getJson(self::API.'/roles')->assertJsonFragment(['slug' => 'supervisor', 'visibility' => null]);
        $this->actingAsStaff($this->branchUser($this->branchA))->getJson(self::API.'/auth/me')
            ->assertJsonPath('data.data_access.hidden_documents', ['cv']);
    }

    public function test_a_branch_user_sees_and_changes_only_their_branchs_files(): void
    {
        $inA = $this->employeeFile(['personal_number' => '501', 'org_unit_id' => $this->underA, 'contract_ends_on' => BusinessDay::today()->addDays(10)->format('Y-m-d')]);
        $inB = $this->employeeFile(['personal_number' => '502', 'org_unit_id' => $this->branchB, 'contract_ends_on' => BusinessDay::today()->addDays(10)->format('Y-m-d')]);
        $branch = $this->branchUser($this->branchA);
        $this->actingAsStaff($branch);

        // The list, the search, the badges: the branch's files only (the unit and the units under it).
        $this->getJson(self::API.'/employees')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $inA->id);
        $this->getJson(self::API.'/employees?q=502')->assertJsonCount(0, 'data');
        $this->getJson(self::API.'/badges')->assertJsonPath('data.employees.contracts_ending_soon', 1);

        // Another branch's file does not exist for them: read, changed, printed, its records, its documents.
        foreach (["/employees/{$inB->id}", "/employees/{$inB->id}/history", "/employees/{$inB->id}/reviews", "/employees/{$inB->id}/forms/basic",
            "/employees/{$inB->id}/documents", "/employees/{$inB->id}/records/summary"] as $path) {
            $this->getJson(self::API.$path)->assertNotFound();
        }
        $this->patchJson(self::API."/employees/{$inB->id}", ['values' => ['phone' => '0991111111']])->assertNotFound();
        $this->getJson(self::API."/employees/{$inA->id}")->assertOk();

        // Their own file stays in the branch.
        $this->patchJson(self::API."/employees/{$inA->id}", ['values' => ['org_unit_id' => $this->branchB]])->assertUnprocessable()
            ->assertJsonValidationErrors(['values.org_unit_id' => __('identity.unit_outside_branch')]);
        $this->patchJson(self::API."/employees/{$inA->id}", ['values' => ['phone' => '0991111111']])->assertCreated();

        // Records: another branch's file is unknown; the register is the branch's.
        $this->postJson(self::API.'/records/debts', ['employee_id' => $inB->id, 'values' => ['amount' => 100]])->assertUnprocessable()
            ->assertJsonPath('errors.employee_id.0', __('records.employee_unknown'));
        $this->postJson(self::API.'/records/debts', ['employee_id' => $inA->id, 'values' => ['amount' => 100]])->assertCreated();
        $this->actingAsStaff($this->admin())->postJson(self::API.'/records/debts', ['employee_id' => $inB->id, 'values' => ['amount' => 200]])->assertCreated();
        $this->actingAsStaff($branch)->getJson(self::API.'/records/debts')->assertJsonCount(1, 'data')->assertJsonPath('data.0.employee.id', $inA->id);
        $this->getJson(self::API.'/record-changes?status=approved')->assertJsonCount(0, 'data');
        $this->getJson(self::API.'/employee-changes?status=approved')->assertJsonCount(1, 'data')->assertJsonPath('data.0.employee.id', $inA->id);
        $this->getJson(self::API.'/employee-changes?mine=1')->assertJsonCount(1, 'data');

        // Central data entry sees every file.
        $this->actingAsStaff($this->staffUser())->getJson(self::API.'/employees')->assertJsonCount(2, 'data');

        // The contract reminders: a branch user is told of their branch's files only.
        Notification::fake();
        $central = $this->staffUser();
        $this->artisan('employees:remind-expiring-contracts')->assertSuccessful();
        Notification::assertSentToTimes($central, ContractEndingSoon::class, 2);
        Notification::assertSentToTimes($branch, ContractEndingSoon::class, 1);
    }

    public function test_hidden_fields_registers_and_documents_are_left_out_and_refused(): void
    {
        $file = $this->employeeFile(['national_number' => '12345678901', 'birth_date' => '1990-01-01', 'phone' => '0933000000',
            'contract_ends_on' => BusinessDay::today()->addDays(10)->format('Y-m-d')]);
        $this->postJson(self::API.'/records/debts', ['employee_id' => $file->id, 'values' => ['amount' => 100]])->assertCreated();
        $this->putJson(self::API.'/roles/data_entry/visibility', [
            'hidden_fields' => ['national_number', 'birth_date', 'contract_ends_on'], 'hidden_registers' => ['debts'], 'hidden_documents' => ['cv'],
        ])->assertOk();
        $entry = $this->staffUser();
        $this->actingAsStaff($entry);

        // The list and the file: hidden values left out, with what is made of them.
        $this->getJson(self::API.'/employees')->assertJsonPath('data.0.national_number', null)
            ->assertJsonPath('data.0.contract_ends_on', null)->assertJsonPath('data.0.contract_days_left', null)
            ->assertJsonPath('data.0.debts_remaining', null)->assertJsonPath('data.0.full_name', $file->fullName());
        $one = $this->getJson(self::API."/employees/{$file->id}")->assertOk()
            ->assertJsonMissingPath('data.fields.national_number')->assertJsonMissingPath('data.fields.birth_date')
            ->assertJsonPath('data.fields.phone.value', '0933000000')
            ->assertJsonPath('data.computed.age', null)->assertJsonPath('data.computed.contract_days_left', null)
            ->assertJsonPath('data.computed.has_debts', null)->json('data');
        $this->assertNotContains('contract_ending', array_column($one['warnings'], 'code'));
        $this->assertNotContains('national_number', collect($one['missing_fields'])->flatMap(fn ($c) => array_column($c['fields'], 'key'))->all());

        // Not searched, filtered or sorted by what is hidden.
        $this->getJson(self::API.'/employees?q=12345678901')->assertJsonCount(0, 'data');
        $this->getJson(self::API.'/employees?contract_ends_within_days=30')->assertUnprocessable()->assertJsonValidationErrors('contract_ends_within_days');
        $this->getJson(self::API.'/employees?sort=contract_ends_on')->assertUnprocessable()->assertJsonValidationErrors('sort');
        $this->getJson(self::API.'/employees?has_debts=1')->assertUnprocessable()->assertJsonValidationErrors('has_debts');

        // Not sent either.
        $this->patchJson(self::API."/employees/{$file->id}", ['values' => ['birth_date' => '1991-01-01']])->assertUnprocessable()
            ->assertJsonValidationErrors(['values.birth_date' => __('identity.field_hidden', ['field' => 'تاريخ الميلاد'])]);

        // The history, the guide, the documents, the forms.
        $history = $this->getJson(self::API."/employees/{$file->id}/history?per_page=200")->assertOk()->json('data');
        $this->assertNotContains('national_number', array_column($history, 'field'));
        $this->assertContains('phone', array_column($history, 'field'));
        $guide = array_column($this->getJson(self::API.'/field-definitions')->json('data'), 'key');
        $this->assertNotContains('national_number', $guide);
        $this->assertNotContains('cv', $guide);
        $this->assertNotContains('cv', array_column($this->getJson(self::API.'/document-kinds')->json('data'), 'key'));
        $this->assertNotContains('cv', array_column($this->getJson(self::API."/employees/{$file->id}/documents")->json('data.slots'), 'kind'));
        $rows = collect($this->getJson(self::API."/employees/{$file->id}/forms/basic")->assertOk()->json('data.sections'))->flatMap(fn ($s) => $s['rows']);
        $this->assertNotContains('national_number', $rows->pluck('key')->all());
        $this->assertContains('phone', $rows->pluck('key')->all());

        // A hidden register does not exist for them.
        $this->getJson(self::API.'/records/debts')->assertNotFound();
        $this->getJson(self::API.'/records/payments')->assertNotFound();
        $this->postJson(self::API.'/records/debts', ['employee_id' => $file->id, 'values' => ['amount' => 50]])->assertNotFound();
        $this->getJson(self::API."/employees/{$file->id}/records/summary")->assertJsonPath('data.debts', null);

        // Dashboards and exports are for those who see everything, whatever the permissions.
        $this->actingAsStaff($this->admin())->postJson(self::API.'/roles/data_entry/permissions', ['permissions' => ['reports.view']])->assertOk();
        $this->actingAsStaff($entry->refresh())->getJson(self::API.'/reports/overview')->assertForbidden()
            ->assertJsonPath('message', __('identity.full_access_needed'));

        // The audit log: their own events only.
        $this->getJson(self::API.'/audit-events')->assertOk()->assertJsonPath('data', fn (array $events) => collect($events)->every(fn ($e) => $e['actor']['id'] === $entry->id));

        // The supervisor still sees all of it.
        $this->actingAsStaff($this->staffUser(StaffRole::Supervisor))->getJson(self::API."/employees/{$file->id}")
            ->assertJsonPath('data.fields.national_number.value', '12345678901')->assertJsonPath('data.computed.has_debts', true);
        $this->assertSame('12345678901', Employee::query()->find($file->id)->national_number);
    }
}
