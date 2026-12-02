<?php

namespace App\Modules\Employees\Notifications;

use App\Modules\Notifications\Notifications\StaffNotice;

/**
 * The nightly check found locked identities that no longer match their fingerprint (D-038, D-056): someone changed
 * them around the application and the database's guard. To every active holder of `identity.review`, each night
 * it stays so.
 */
class IdentityCheckFailed extends StaffNotice
{
    /** The ids sent in the details, at most; `broken` counts them all. */
    public const MAX_IDS = 50;

    /** @param  list<string>  $employeeIds */
    public function __construct(private readonly array $employeeIds, private readonly int $checked) {}

    public function kind(): string
    {
        return 'identity_check_failed';
    }

    public function title(): string
    {
        return 'تغيّرت هويات مثبتة خارج النظام';
    }

    public function message(): string
    {
        return 'وجد الفحص الليلي '.count($this->employeeIds).' من '.$this->checked.' هوية مثبتة لا تطابق بصمتها: غُيّرت خارج النظام.';
    }

    /** `employee_ids` (at most 50), `broken` (how many), `checked` (how many locked identities were checked). */
    public function details(): array
    {
        return [
            'employee_ids' => array_slice($this->employeeIds, 0, self::MAX_IDS),
            'broken' => count($this->employeeIds),
            'checked' => $this->checked,
        ];
    }
}
