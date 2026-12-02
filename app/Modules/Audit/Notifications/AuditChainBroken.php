<?php

namespace App\Modules\Audit\Notifications;

use App\Modules\Notifications\Notifications\StaffNotice;

/**
 * The nightly check of the audit log failed (D-057): seals that no longer match their events (the log was changed
 * around the application), or events left unsealed (the scheduler is not running). To every active holder of
 * `audit.view`, each night it stays so.
 */
class AuditChainBroken extends StaffNotice
{
    /** The seal ids sent in the details, at most; `broken` counts them all. */
    public const MAX_IDS = 50;

    /** @param  list<int>  $sealIds */
    public function __construct(private readonly array $sealIds, private readonly int $unsealed, private readonly int $seals) {}

    public function kind(): string
    {
        return 'audit_chain_broken';
    }

    public function title(): string
    {
        return $this->sealIds === [] ? 'أحداث في سجل التدقيق لم تُختم' : 'تغيّر سجل التدقيق خارج النظام';
    }

    public function message(): string
    {
        $parts = [];

        if ($this->sealIds !== []) {
            $parts[] = 'وجد الفحص الليلي '.count($this->sealIds).' من '.$this->seals.' ختمًا لا يطابق أحداثه: غُيّر السجل خارج النظام.';
        }

        if ($this->unsealed > 0) {
            $parts[] = $this->unsealed.' حدثًا مضى عليه أكثر من ساعة دون ختم: تأكد من أن خدمة الجدولة تعمل.';
        }

        return implode(' ', $parts);
    }

    /** `seal_ids` (at most 50), `broken` (how many seals), `unsealed` (events older than an hour), `seals` (checked). */
    public function details(): array
    {
        return [
            'seal_ids' => array_slice($this->sealIds, 0, self::MAX_IDS),
            'broken' => count($this->sealIds),
            'unsealed' => $this->unsealed,
            'seals' => $this->seals,
        ];
    }
}
