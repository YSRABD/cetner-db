<?php

namespace App\Modules\Employees\Support;

use App\Modules\Employees\Enums\ChangeSetKind;
use Illuminate\Support\Facades\DB;

/**
 * Who a file is about before its addition is approved (feedback item 2): a waiting, refused or withdrawn file holds
 * nothing (`employees_unapproved_file_is_empty`), so its name and numbers are read from its addition's change set.
 */
final class AdditionValues
{
    private const FIELDS = ['personal_number', 'national_number', 'first_name', 'father_name', 'family_name'];

    /**
     * @param  list<string>  $employeeIds  files that are not active
     * @return array<string, array{personal_number: ?string, national_number: ?string, full_name: ?string}>
     */
    public static function forMany(array $employeeIds): array
    {
        if ($employeeIds === []) {
            return [];
        }

        $values = [];

        $rows = DB::table('employee_change_items AS i')
            ->join('employee_change_sets AS s', 's.id', '=', 'i.change_set_id')
            ->where('s.kind', ChangeSetKind::Create->value)
            ->whereIn('s.employee_id', $employeeIds)
            ->whereIn('i.field', self::FIELDS)
            ->get(['s.employee_id', 'i.field', 'i.new_value']);

        foreach ($rows as $row) {
            $values[$row->employee_id][$row->field] = json_decode((string) $row->new_value, true);
        }

        return array_map(fn (array $v) => [
            'personal_number' => $v['personal_number'] ?? null,
            'national_number' => $v['national_number'] ?? null,
            'full_name' => self::name($v),
        ], $values);
    }

    /** @return array{personal_number: ?string, national_number: ?string, full_name: ?string} */
    public static function of(string $employeeId): array
    {
        return self::forMany([$employeeId])[$employeeId] ?? ['personal_number' => null, 'national_number' => null, 'full_name' => null];
    }

    /** @param  array<string, mixed>  $values */
    private static function name(array $values): ?string
    {
        $name = trim(implode(' ', array_filter([$values['first_name'] ?? null, $values['father_name'] ?? null, $values['family_name'] ?? null])));

        return $name === '' ? null : $name;
    }
}
