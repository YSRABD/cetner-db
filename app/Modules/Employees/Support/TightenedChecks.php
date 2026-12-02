<?php

namespace App\Modules\Employees\Support;

use Illuminate\Support\Facades\DB;

/**
 * The checks the owner tightened on 1 and 2 Dec (D-056, D-057), the first ones by editing the table's first
 * migration: a server migrated before then never ran them. They are added wherever no stored file breaks them; a file that does would make every later
 * change to it fail, so such a check waits, and `employees:tighten-checks` lists those files and adds it once they
 * are corrected. The field rules (FieldCatalogue) already refuse such values in Arabic.
 */
final class TightenedChecks
{
    /** constraint => [its condition, the field it reads] */
    public const CHECKS = [
        'employees_national_number_digits' => ["national_number IS NULL OR national_number ~ '^[0-9]{11,20}$'", 'national_number'],
        'employees_registry_number_digits' => ["registry_number IS NULL OR registry_number ~ '^[0-9]{1,10}$'", 'registry_number'],
        'employees_height_cm_range' => ['height_cm IS NULL OR height_cm BETWEEN 30 AND 300', 'height_cm'],
        // 2 Dec (D-057): the guardian's number as the employee's; no count when «هل اعتمر» or «هل أدى فريضة الحج» is «لا».
        'employees_guardian_national_number_digits' => ["guardian_national_number IS NULL OR guardian_national_number ~ '^[0-9]{11,20}$'", 'guardian_national_number'],
        'employees_umrah_count_range' => ['umrah_count IS NULL OR (umrah_count BETWEEN 0 AND 100 AND did_umrah IS NOT FALSE)', 'umrah_count'],
        'employees_hajj_count_range' => ['hajj_count IS NULL OR (hajj_count BETWEEN 0 AND 100 AND did_hajj IS NOT FALSE)', 'hajj_count'],
    ];

    /**
     * Each check, replaced by its tightened form when no file breaks it.
     *
     * @return array<string, list<array{id: string, personal_number: ?string, value: mixed}>> the checks left waiting, with the files that break them
     */
    public static function apply(): array
    {
        $waiting = [];

        foreach (self::CHECKS as $name => [$condition, $field]) {
            $breaking = DB::table('employees')->whereRaw("NOT ({$condition})")->orderBy('personal_number')
                ->get(['id', 'personal_number', $field.' AS value'])->map(fn ($r) => (array) $r)->all();

            if ($breaking !== []) {
                $waiting[$name] = $breaking;

                continue;
            }

            DB::statement("ALTER TABLE employees DROP CONSTRAINT IF EXISTS {$name}");
            DB::statement("ALTER TABLE employees ADD CONSTRAINT {$name} CHECK ({$condition})");
        }

        return $waiting;
    }
}
