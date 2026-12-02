<?php

namespace App\Modules\Employees\Http\Resources;

use App\Modules\Employees\Models\Employee;
use App\Modules\Employees\Support\EmployeeComputed;
use App\Modules\Employees\Support\ValueLabels;
use App\Modules\Identity\Support\DataAccess;
use App\Modules\Records\Enums\RecordType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A row of the employees list: who, where, status, contract, completeness, overdue cycles, pending changes.
 *
 * @mixin Employee
 */
class EmployeeSummaryResource extends JsonResource
{
    public static ?ValueLabels $labels = null;

    /** @var array<string, array<string, array{overdue: bool}>> */
    public static array $reviews = [];

    /** @var array<string, int> */
    public static array $pending = [];

    /** @var array<string, string> employee id => what is left of their debts */
    public static array $debts = [];

    /** @var array<string, array{personal_number: ?string, national_number: ?string, full_name: ?string}> files not yet approved => who their addition names */
    public static array $additions = [];

    public function toArray(Request $request): array
    {
        $labels = self::$labels ??= new ValueLabels;
        $reviews = self::$reviews[$this->id] ?? [];
        $active = $this->isActive();
        // A file not yet approved holds nothing: who it is about comes from its addition (feedback item 2).
        $addition = $active ? [] : (self::$additions[$this->id] ?? []);
        // What the user cannot see is null (D-058).
        $access = DataAccess::current();
        $seen = fn (string $field, mixed $value) => $access->seesField($field) ? $value : null;

        return [
            'id' => $this->id,
            'file_status' => $this->file_status->value,
            'file_status_label' => $this->file_status->label(),
            /** The approved values; for a file not yet approved, those its addition proposes. */
            'personal_number' => $addition['personal_number'] ?? $this->personal_number,
            'national_number' => $seen('national_number', $addition['national_number'] ?? $this->national_number),
            'full_name' => $addition['full_name'] ?? $this->fullName(),
            'identity_locked' => $this->identity_locked_at !== null,
            /** `{id, name_ar, archived}`, name_ar being the unit's path (the register's «جهة العمل الحالية»). */
            'org_unit' => $seen('org_unit_id', $labels->ref('org_unit_id', $this->org_unit_id)),
            'employee_status' => $seen('employee_status_id', $labels->ref('employee_status_id', $this->employee_status_id)),
            'job_status' => $seen('job_status_id', $labels->ref('job_status_id', $this->job_status_id)),
            'job_title' => $seen('job_title_id', $labels->ref('job_title_id', $this->job_title_id)),
            /** «تاريخ التقديم»: the day the file was approved. */
            'application_date' => $this->activated_at?->setTimezone(config('hr.timezone'))->format('Y-m-d'),
            'contract_ends_on' => $seen('contract_ends_on', $this->contract_ends_on?->format('Y-m-d')),
            'contract_days_left' => $seen('contract_ends_on', EmployeeComputed::contractDaysLeft($this->resource)),
            /** Null until the file is approved, as is `missing_count`: nothing is counted before. */
            'completeness' => $active ? (float) $this->completeness : null,
            'missing_count' => $active ? array_sum(array_map('count', $this->missing_fields ?? [])) : null,
            /** @var list<string> */
            'overdue_cycles' => array_keys(array_filter($reviews, fn ($r) => $r['overdue'])),
            'pending_changes' => self::$pending[$this->id] ?? 0,
            /** «إجمالي الديون المتبقية»: 0.00 when nothing is owed (D-044); null when the debts register is hidden (D-058). */
            'debts_remaining' => $access->seesRegister(RecordType::Debts) ? (self::$debts[$this->id] ?? '0.00') : null,
        ];
    }
}
