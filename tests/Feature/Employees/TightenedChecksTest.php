<?php

namespace Tests\Feature\Employees;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** D-056: the owner's tightened checks, refused in Arabic and added to a server migrated before them. */
class TightenedChecksTest extends TestCase
{
    public function test_the_field_rules_refuse_what_the_checks_refuse(): void
    {
        $file = $this->employeeFile();
        $this->actingAsStaff($this->admin());

        foreach (['national_number' => '1234567', 'registry_number' => 'ab12', 'height_cm' => 20] as $field => $value) {
            $this->patchJson(self::API."/employees/{$file->id}", ['values' => [$field => $value]])
                ->assertUnprocessable()->assertJsonValidationErrors("values.{$field}");
        }

        $this->patchJson(self::API."/employees/{$file->id}", ['values' => ['registry_number' => '١٢٣', 'height_cm' => 175]])->assertCreated();
        $this->assertSame('123', $file->refresh()->registry_number);
    }

    public function test_a_check_waits_for_the_files_that_break_it(): void
    {
        $file = $this->employeeFile();
        // A server migrated before the owner's edit: no registry check, and a file it would refuse.
        DB::statement('ALTER TABLE employees DROP CONSTRAINT employees_registry_number_digits');
        DB::table('employees')->where('id', $file->id)->update(['registry_number' => 'قيد 12']);

        $this->artisan('employees:tighten-checks')->expectsOutputToContain('employees_registry_number_digits waits: 1 files')->assertFailed();
        $this->assertFalse($this->hasCheck('employees_registry_number_digits'));
        $this->assertTrue($this->hasCheck('employees_national_number_digits'));

        DB::table('employees')->where('id', $file->id)->update(['registry_number' => '12']);
        $this->artisan('employees:tighten-checks')->expectsOutput('Every tightened check is in place.')->assertSuccessful();
        $this->assertTrue($this->hasCheck('employees_registry_number_digits'));

        $this->expectException(QueryException::class);
        DB::table('employees')->where('id', $file->id)->update(['registry_number' => 'قيد']);
    }

    private function hasCheck(string $name): bool
    {
        return DB::table('pg_constraint')->where('conname', $name)->exists();
    }
}
