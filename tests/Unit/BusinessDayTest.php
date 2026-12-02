<?php

namespace Tests\Unit;

use App\Modules\Employees\Models\Employee;
use App\Modules\Employees\Support\EmployeeComputed;
use App\Support\BusinessDay;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class BusinessDayTest extends TestCase
{
    public function test_the_next_day_starts_at_midnight_in_damascus(): void
    {
        $this->assertSame('2026-11-21T21:00:00+00:00', BusinessDay::startOfNext(Carbon::parse('2026-11-21 08:00:00'))->toIso8601String());
        // 22:30 UTC is already the next day in Damascus.
        $this->assertSame('2026-11-22T21:00:00+00:00', BusinessDay::startOfNext(Carbon::parse('2026-11-21 22:30:00'))->toIso8601String());
    }

    public function test_a_business_day_is_bounded_in_utc(): void
    {
        [$start, $end] = BusinessDay::bounds('2026-11-21');

        $this->assertSame('2026-11-20T21:00:00+00:00', $start->toIso8601String());
        $this->assertSame('2026-11-21T21:00:00+00:00', $end->toIso8601String());
    }

    /** D-056: a stored date (midnight UTC) against today (midnight in Damascus) counts whole calendar days. */
    public function test_days_and_years_count_calendar_dates_on_the_edge_days(): void
    {
        foreach (['2026-12-02 00:30:00', '2026-12-02 08:00:00', '2026-12-02 23:59:00'] as $damascus) {
            Carbon::setTestNow(Carbon::parse($damascus, 'Asia/Damascus'));
            $file = fn (array $values) => (new Employee)->forceFill($values);

            foreach (['2026-12-01' => -1, '2026-11-22' => -10, '2026-12-02' => 0, '2026-12-03' => 1, '2027-12-02' => 365] as $ends => $left) {
                $this->assertSame($left, EmployeeComputed::contractDaysLeft($file(['contract_ends_on' => $ends])), "ends {$ends} at {$damascus}");
            }

            $this->assertSame(30, EmployeeComputed::age($file(['birth_date' => '1996-12-02'])), "birthday at {$damascus}");
            $this->assertSame(29, EmployeeComputed::age($file(['birth_date' => '1996-12-03'])));
            $this->assertSame(30, EmployeeComputed::age($file(['birth_date' => '1996-12-01'])));
            $this->assertSame(1.0, EmployeeComputed::serviceYears($file(['appointment_date' => '2025-12-02'])));
        }

        $this->assertSame(-3, BusinessDay::daysBetween('2026-03-04', Carbon::parse('2026-03-01 23:00:00', 'Asia/Damascus')));
        $this->assertSame(2, BusinessDay::yearsBetween('2024-02-29', '2026-03-01'));
        Carbon::setTestNow();
    }
}
