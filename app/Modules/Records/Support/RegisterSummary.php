<?php

namespace App\Modules\Records\Support;

use App\Modules\Records\Enums\RecordType;
use App\Modules\Settings\Models\WorkSettings;
use App\Support\BusinessDay;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The tiles over a register (feedback item 3, D-055): what the register's filters select, counted over the approved
 * records only (D-041: a waiting addition is shown, never counted). One query per figure group, whatever the size.
 * Rates are ratios from 0 to 1, as a record's `absence_rate`; money is text with two decimals.
 */
final class RegisterSummary
{
    /** The register types that have tiles. */
    public const TYPES = ['attendance', 'conduct', 'debts'];

    /** Conduct kinds counted together, by their list items' codes (renaming an item changes nothing). */
    public const CONDUCT_GROUPS = [
        'commendations' => ['thanks', 'commendation'],
        'warnings' => ['alert', 'warning'],
        'penalties' => ['punishment', 'violation'],
    ];

    /**
     * @param  array<string, mixed>  $filters  the register's filters (RecordIndexRequest)
     * @return array<string, mixed>
     */
    public static function of(RecordType $type, array $filters): array
    {
        return match ($type) {
            RecordType::Attendance => self::attendance($filters),
            RecordType::Conduct => self::conduct($filters),
            RecordType::Debts => self::debts($filters),
            default => throw new \InvalidArgumentException("No summary for {$type->value}."),
        };
    }

    /** The approved records the filters select, without order or paging, as a subquery `r`. */
    private static function selected(RecordType $type, array $filters): Builder
    {
        unset($filters['sort'], $filters['direction'], $filters['page'], $filters['per_page'], $filters['deleted']);
        $records = RecordRegister::query($type, ['review_status' => RecordRegister::APPROVED] + $filters)->reorder()->toBase();

        return DB::query()->fromSub($records, 'r');
    }

    /**
     * @return array{records: int, employees: int, planned_days_average: ?float, daily_hours: float, planned_hours: ?float, attendance_rate: ?float, previous_month: ?array{year: int, month: int, attendance_rate: ?float}, high_absence: int, high_absence_rate: float, employees_without_absence: int}
     */
    public static function attendance(array $filters): array
    {
        $row = self::selected(RecordType::Attendance, $filters)->selectRaw(<<<'SQL'
            count(*) AS records,
            count(DISTINCT employee_id) AS employees,
            avg(planned_days) AS planned_average,
            sum(planned_days) AS planned,
            sum(attended_days) AS attended,
            count(*) FILTER (WHERE planned_days > 0 AND absent_days / planned_days >= ?) AS high_absence,
            count(DISTINCT employee_id) FILTER (WHERE absent_days > 0) AS employees_absent
            SQL, [$threshold = RecordComputed::thresholdFromSettings()])->first();

        $dailyHours = (float) WorkSettings::current()->daily_hours;
        $average = $row->planned_average === null ? null : round((float) $row->planned_average, 2);
        $month = self::singleMonth($filters);
        $previous = null;

        if ($month !== null) {
            $before = BusinessDay::today()->setDate($month[0], $month[1], 1)->subMonthNoOverflow();
            $earlier = $filters;
            unset($earlier['from'], $earlier['to']);
            $p = self::selected(RecordType::Attendance, ['year' => $before->year, 'month' => $before->month] + $earlier)
                ->selectRaw('sum(planned_days) AS planned, sum(attended_days) AS attended')->first();
            $previous = ['year' => $before->year, 'month' => $before->month, 'attendance_rate' => self::rate($p->attended, $p->planned)];
        }

        return [
            'records' => (int) $row->records,
            'employees' => (int) $row->employees,
            /** The average record's planned days. */
            'planned_days_average' => $average,
            /** The branch's working day, in hours (its end less its start). */
            'daily_hours' => $dailyHours,
            /** «الساعات المخططة»: the average record's planned days times the daily hours. */
            'planned_hours' => $average === null ? null : round($average * $dailyHours, 2),
            /** Attended days over planned days, 0 to 1; null without planned days. */
            'attendance_rate' => self::rate($row->attended, $row->planned),
            /** When the filters select one month: the same filters a month earlier. Null otherwise. */
            'previous_month' => $previous,
            /** Records at or above the branch's absence threshold. */
            'high_absence' => (int) $row->high_absence,
            /** That threshold, 0 to 1. */
            'high_absence_rate' => $threshold,
            /** Employees with records here and no absent day in any of them (no record marks a month complete, OD-26). */
            'employees_without_absence' => (int) $row->employees - (int) $row->employees_absent,
        ];
    }

    /**
     * @return array{records: int, employees: int, by_type: list<array{id: int, code: ?string, name_ar: string, count: int}>, groups: array{commendations: int, warnings: int, penalties: int}, commendations_share: ?float, under_investigation: int}
     */
    public static function conduct(array $filters): array
    {
        $byType = self::selected(RecordType::Conduct, $filters)
            ->join('conduct_types AS t', 't.id', '=', 'r.conduct_type_id')
            ->groupBy('t.id', 't.code', 't.label', 't.sort_order')->orderBy('t.sort_order')
            ->selectRaw('t.id, t.code, t.label AS name_ar, count(*) AS n')->get();

        $row = self::selected(RecordType::Conduct, $filters)
            ->leftJoin('conduct_statuses AS st', 'st.id', '=', 'r.conduct_status_id')
            ->selectRaw("count(*) AS records, count(DISTINCT r.employee_id) AS employees, count(*) FILTER (WHERE st.code = 'under_investigation') AS investigating")
            ->first();

        $groups = array_map(fn (array $codes) => (int) $byType->whereIn('code', $codes)->sum('n'), self::CONDUCT_GROUPS);

        return [
            'records' => (int) $row->records,
            'employees' => (int) $row->employees,
            /** Every kind that has records here, in the list's order. */
            'by_type' => $byType->map(fn ($t) => ['id' => (int) $t->id, 'code' => $t->code, 'name_ar' => $t->name_ar, 'count' => (int) $t->n])->values()->all(),
            /** Thanks and commendations, notices and warnings, penalties and violations (CONDUCT_GROUPS). */
            'groups' => $groups,
            /** Thanks and commendations over all records, 0 to 1; null without records. */
            'commendations_share' => self::rate($groups['commendations'], $row->records),
            /** «قيد التحقيق». */
            'under_investigation' => (int) $row->investigating,
        ];
    }

    /**
     * @return array{records: int, employees: int, total_amount: string, paid_amount: string, collection_rate: ?float, remaining_amount: string, overdue: int, creditors: list<string>}
     */
    public static function debts(array $filters): array
    {
        $row = self::selected(RecordType::Debts, $filters)->selectRaw(<<<'SQL'
            count(*) AS records,
            count(DISTINCT employee_id) AS employees,
            coalesce(sum(amount), 0) AS total,
            coalesce(sum(amount - remaining_amount), 0) AS paid,
            coalesce(sum(remaining_amount) FILTER (WHERE remaining_amount > 0), 0) AS remaining,
            count(*) FILTER (WHERE remaining_amount > 0 AND due_on < ?) AS overdue
            SQL, [BusinessDay::today()->format('Y-m-d')])->first();

        $creditors = self::selected(RecordType::Debts, $filters)->whereNotNull('creditor')
            ->distinct()->orderBy('creditor')->pluck('creditor')->all();

        $money = fn ($v) => number_format((float) $v, 2, '.', '');

        return [
            'records' => (int) $row->records,
            'employees' => (int) $row->employees,
            'total_amount' => $money($row->total),
            /** Paid so far: the amount paid when recorded and every payment since. */
            'paid_amount' => $money($row->paid),
            /** Paid over the total, 0 to 1; null without debts. */
            'collection_rate' => self::rate($row->paid, $row->total),
            'remaining_amount' => $money($row->remaining),
            /** Debts with something left whose «تاريخ الاستحقاق» has passed. */
            'overdue' => (int) $row->overdue,
            /** The creditors these debts name, for the creditor filter. */
            'creditors' => array_values(array_map('strval', $creditors)),
        ];
    }

    /** @return ?array{0: int, 1: int} the year and month, when the filters select exactly one month */
    private static function singleMonth(array $filters): ?array
    {
        if (! empty($filters['year']) && ! empty($filters['month']) && empty($filters['from']) && empty($filters['to'])) {
            return [(int) $filters['year'], (int) $filters['month']];
        }

        $from = $filters['from'] ?? null;
        $to = $filters['to'] ?? null;

        if ($from !== null && $to !== null && substr($from, 0, 7) === substr($to, 0, 7) && empty($filters['year']) && empty($filters['month'])) {
            return [(int) substr($from, 0, 4), (int) substr($from, 5, 2)];
        }

        return null;
    }

    private static function rate(mixed $part, mixed $whole): ?float
    {
        return (float) $whole > 0 ? round((float) $part / (float) $whole, 4) : null;
    }
}
