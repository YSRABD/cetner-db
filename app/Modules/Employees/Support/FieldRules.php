<?php

namespace App\Modules\Employees\Support;

use App\Modules\Employees\Models\Employee;

/**
 * Rules between fields (D-057): what one value allows of another, on the values sent merged with the stored ones.
 * A pair already wrong in the file does not block a change that touches neither of its fields.
 */
final class FieldRules
{
    /** «هل اعتمر» / «هل أدى فريضة الحج» => their count: no count when the answer is «لا» (owner, 2 Dec). */
    public const ANSWERED_COUNTS = ['did_umrah' => 'umrah_count', 'did_hajj' => 'hajj_count'];

    /**
     * Every rule broken by these values.
     *
     * @param  array<string, mixed>  $values  normal-form values being sent (FieldValues)
     * @return array<string, string> field => Arabic message
     */
    public static function problems(array $values, ?Employee $stored = null): array
    {
        return self::contractOrder($values, $stored) + self::answeredCounts($values, $stored);
    }

    /** @return array<string, string> */
    public static function contractOrder(array $values, ?Employee $stored = null): array
    {
        if (! array_key_exists('contract_starts_on', $values) && ! array_key_exists('contract_ends_on', $values)) {
            return [];
        }

        $starts = self::merged('contract_starts_on', $values, $stored);
        $ends = self::merged('contract_ends_on', $values, $stored);

        return $starts !== null && $ends !== null && $ends < $starts
            ? ['contract_ends_on' => __('employees.contract_ends_before_start')]
            : [];
    }

    /** @return array<string, string> */
    public static function answeredCounts(array $values, ?Employee $stored = null): array
    {
        $problems = [];

        foreach (self::ANSWERED_COUNTS as $question => $count) {
            if (! array_key_exists($question, $values) && ! array_key_exists($count, $values)) {
                continue;
            }

            if (self::merged($question, $values, $stored) === false && self::merged($count, $values, $stored) !== null) {
                $problems[$count] = __('employees.count_without_yes', [
                    'count' => FieldCatalogue::get($count)['label'],
                    'question' => FieldCatalogue::get($question)['label'],
                ]);
            }
        }

        return $problems;
    }

    private static function merged(string $field, array $values, ?Employee $stored): mixed
    {
        return array_key_exists($field, $values) ? $values[$field] : ($stored ? FieldValues::current($stored, $field) : null);
    }
}
