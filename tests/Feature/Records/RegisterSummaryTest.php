<?php

namespace Tests\Feature\Records;

use Tests\TestCase;

/** Feedback item 3, D-055: a register's tiles count what its filters select, the approved records only. */
class RegisterSummaryTest extends TestCase
{
    public function test_the_attendance_tiles_with_the_month_before(): void
    {
        $a = $this->employeeFile(['personal_number' => '920001']);
        $b = $this->employeeFile(['personal_number' => '920002']);
        $this->actingAsStaff($this->admin());
        $month = fn ($who, $m, $planned, $attended) => $this->postJson(self::API.'/records/attendance', ['employee_id' => $who->id, 'values' => [
            'year' => 2026, 'month' => $m, 'planned_days' => $planned, 'attended_days' => $attended,
        ]])->assertCreated();

        $month($a, 9, 20, 20);
        $month($b, 9, 20, 15);
        $month($a, 10, 22, 22);
        $month($b, 10, 22, 22);
        // Data entry's month waits for review: shown in the register, not counted.
        $this->actingAsStaff($this->staffUser())->postJson(self::API.'/records/attendance', ['employee_id' => $b->id, 'values' => [
            'year' => 2026, 'month' => 11, 'planned_days' => 20, 'attended_days' => 1,
        ]])->assertCreated();

        $hours = (float) $this->getJson(self::API.'/settings/work')->json('data.daily_hours');

        $this->getJson(self::API.'/records/attendance/summary?year=2026&month=10')->assertOk()
            ->assertJsonPath('data.records', 2)
            ->assertJsonPath('data.employees', 2)
            ->assertJsonPath('data.planned_days_average', 22)
            ->assertJsonPath('data.planned_hours', fn ($h) => abs($h - 22 * $hours) < 0.001)
            ->assertJsonPath('data.attendance_rate', 1)
            ->assertJsonPath('data.previous_month', ['year' => 2026, 'month' => 9, 'attendance_rate' => 0.875])
            ->assertJsonPath('data.high_absence', 0)
            ->assertJsonPath('data.employees_without_absence', 2);

        // A period of several months has no «month before»; the waiting November is not counted.
        $this->getJson(self::API.'/records/attendance/summary?from=2026-09-01&to=2026-11-30')->assertOk()
            ->assertJsonPath('data.records', 4)
            ->assertJsonPath('data.previous_month', null)
            ->assertJsonPath('data.high_absence', 1)
            ->assertJsonPath('data.employees_without_absence', 1);

        // The register's own filters narrow it.
        $this->getJson(self::API.'/records/attendance/summary?q=920002&year=2026&month=9')
            ->assertJsonPath('data.records', 1)->assertJsonPath('data.attendance_rate', 0.75)
            ->assertJsonPath('data.previous_month.attendance_rate', null);
    }

    public function test_the_conduct_tiles_count_by_the_kinds_codes(): void
    {
        $employee = $this->employeeFile();
        $this->actingAsStaff($this->admin());
        $record = fn ($code, $status = null) => $this->postJson(self::API.'/records/conduct', ['employee_id' => $employee->id, 'values' => array_filter([
            'occurred_on' => '2026-06-01', 'conduct_type_id' => $this->itemId('conduct_type', $code),
            'conduct_status_id' => $status ? $this->itemId('conduct_status', $status) : null,
        ])])->assertCreated();

        $record('thanks');
        $record('commendation');
        $record('alert');
        $record('violation', 'under_investigation');
        $record('complaint', 'decided');

        $this->getJson(self::API.'/records/conduct/summary?year=2026')->assertOk()
            ->assertJsonPath('data.records', 5)
            ->assertJsonPath('data.groups', ['commendations' => 2, 'warnings' => 1, 'penalties' => 1])
            ->assertJsonPath('data.commendations_share', 0.4)
            ->assertJsonPath('data.under_investigation', 1)
            ->assertJsonCount(5, 'data.by_type')
            ->assertJsonFragment(['code' => 'commendation', 'name_ar' => 'تنويه', 'count' => 1]);

        $this->getJson(self::API.'/records/conduct/summary?year=2025')
            ->assertJsonPath('data.records', 0)->assertJsonPath('data.commendations_share', null)->assertJsonPath('data.by_type', []);
    }

    public function test_the_debt_tiles_and_their_creditors(): void
    {
        $employee = $this->employeeFile();
        $this->actingAsStaff($this->admin());
        $debt = fn (array $values) => $this->postJson(self::API.'/records/debts', ['employee_id' => $employee->id, 'values' => $values])->assertCreated();

        $debt(['creditor' => 'الجمعية', 'amount' => 1000, 'paid_amount' => 250, 'due_on' => '2020-01-01']);
        $debt(['creditor' => 'المصرف', 'amount' => 3000, 'paid_amount' => 3000]);
        $debt(['creditor' => 'الجمعية', 'amount' => 1000]);

        $this->getJson(self::API.'/records/debts/summary')->assertOk()
            ->assertJsonPath('data.records', 3)
            ->assertJsonPath('data.total_amount', '5000.00')
            ->assertJsonPath('data.paid_amount', '3250.00')
            ->assertJsonPath('data.collection_rate', 0.65)
            ->assertJsonPath('data.remaining_amount', '1750.00')
            ->assertJsonPath('data.overdue', 1)
            ->assertJsonPath('data.creditors', ['الجمعية', 'المصرف']);

        $this->getJson(self::API.'/records/debts/summary?creditor=جمعية')->assertJsonPath('data.records', 2)->assertJsonPath('data.creditors', ['الجمعية']);
        $this->getJson(self::API.'/records/movements/summary')->assertNotFound();
        $this->actingAsStaff($this->staffUser())->getJson(self::API.'/records/debts/summary')->assertOk();
    }
}
