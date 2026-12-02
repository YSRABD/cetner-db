<?php

namespace App\Modules\Employees\Http\Resources;

use App\Modules\Documents\Support\DocumentCatalogue;
use App\Modules\Documents\Support\DocumentQueries;
use App\Modules\Employees\Enums\ChangeSetStatus;
use App\Modules\Employees\Enums\Cycle;
use App\Modules\Employees\Models\Employee;
use App\Modules\Employees\Support\AdditionValues;
use App\Modules\Employees\Support\EmployeeComputed;
use App\Modules\Employees\Support\EmployeeDerived;
use App\Modules\Employees\Support\EmployeeWarnings;
use App\Modules\Employees\Support\FieldDefinitions;
use App\Modules\Employees\Support\FieldValues;
use App\Modules\Employees\Support\IdentityLock;
use App\Modules\Employees\Support\ReviewStatus;
use App\Modules\Employees\Support\ValueLabels;
use App\Modules\Identity\Http\Resources\StaffUserSummaryResource;
use App\Modules\Identity\Support\DataAccess;
use App\Modules\Records\Enums\RecordType;
use App\Modules\Records\Support\DebtTotals;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The file: every field's approved value with the changes waiting beside it (D-033), the workbook's formulas
 * (D-035), completeness and missing fields, warnings (D-037) and the four cycles (D-036). A data entry role's hidden
 * fields, registers and documents are left out, with what is made of them (D-058): a computed value is null when a
 * field it comes from is hidden. `completeness` stays the whole file's.
 *
 * @mixin Employee
 */
class EmployeeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $labels = new ValueLabels;
        $access = DataAccess::current();
        $sets = $this->changeSets()->where('status', ChangeSetStatus::Pending)->with(['items', 'submitter'])->orderBy('submitted_at')->get();
        $pending = [];

        foreach ($sets as $set) {
            foreach ($set->items as $item) {
                if (! $access->seesField($item->field)) {
                    continue;
                }

                $labels->add($item->field, $item->new_value);
                $pending[$item->field][] = [
                    'change_set_id' => $set->id,
                    'value' => $item->new_value,
                    'display' => null,
                    'submitted_by' => new StaffUserSummaryResource($set->submitter),
                    'submitted_at' => $set->submitted_at->toIso8601String(),
                    'needs_identity_review' => $set->needs_identity_review,
                ];
            }
        }

        $fields = [];

        foreach (FieldDefinitions::fields() as $key => $definition) {
            if (! $access->seesField($key)) {
                continue;
            }

            $value = FieldValues::current($this->resource, $key);
            $labels->add($key, $value);
            $fields[$key] = [$definition, $value];
        }

        $reviews = $this->isActive() ? ReviewStatus::of($this->id) : [];
        // A file not yet approved holds nothing: who it is about comes from its addition (feedback item 2).
        $addition = $this->isActive() ? null : AdditionValues::of($this->id);
        $missing = $this->isActive() ? collect($this->missing_fields ?? []) : null;
        // A missing key is a field, a counted attachment, or the unit's second level.
        $seesMissing = fn (string $k) => match (true) {
            $k === EmployeeDerived::SECOND_LEVEL => $access->seesField('org_unit_id'),
            isset(DocumentCatalogue::FILE_KINDS[$k]) => $access->seesDocument($k),
            default => $access->seesField($k),
        };
        $visibleMissing = ($missing ?? collect())
            ->map(fn ($keys) => array_values(array_filter($keys, $seesMissing)))
            ->filter(fn ($keys) => $keys !== []);
        $service = ['assignment_date', 'appointment_date', 'contract_signed_on', 'discharge_date'];
        $debts = $access->seesRegister(RecordType::Debts) ? DebtTotals::of($this->id)
            : ['has_debts' => null, 'total_remaining' => null, 'open_debts' => null, 'overdue_debts' => null];

        return [
            'id' => $this->id,
            'file_status' => $this->file_status->value,
            'file_status_label' => $this->file_status->label(),
            /** The approved name; for a file not yet approved, the name its addition proposes. */
            'full_name' => $addition['full_name'] ?? $this->fullName(),
            /** The approved «الرقم الذاتي»; for a file not yet approved, the one its addition proposes. */
            'personal_number' => $addition['personal_number'] ?? $this->personal_number,
            'created_at' => $this->created_at?->toIso8601String(),
            'activated_at' => $this->activated_at?->toIso8601String(),
            /** «تاريخ التقديم»: the day the file was approved (owner, 25 Nov), a Damascus date. */
            'application_date' => $this->activated_at?->setTimezone(config('hr.timezone'))->format('Y-m-d'),
            /** The identity lock (D-034): once locked, the six identity fields are never changed. */
            'identity' => [
                'locked' => IdentityLock::isLocked($this->resource),
                'locked_at' => $this->identity_locked_at?->toIso8601String(),
                'locked_by' => $this->identityLocker ? new StaffUserSummaryResource($this->identityLocker) : null,
            ],
            'fields' => collect($fields)->map(fn ($pair, $key) => [
                'label' => $pair[0]->label_ar,
                'section' => $pair[0]->section_ar,
                'cycle' => $pair[0]->cycle->value,
                'type' => $pair[0]->type,
                'identity' => $pair[0]->identity,
                /** A locked identity value: refused for everyone. */
                'locked' => $pair[0]->identity && IdentityLock::isLocked($this->resource) && $pair[1] !== null,
                'value' => $pair[1],
                'display' => $labels->display($key, $pair[1]),
                /** A list or unit value as `{id, name_ar, archived}` (the hiring system's shape); null otherwise. */
                'item' => $labels->ref($key, $pair[1]),
                /** @var list<array{change_set_id: string, value: string|int|float|bool|null, display: ?string, submitted_by: StaffUserSummaryResource, submitted_at: string, needs_identity_review: bool}> */
                'pending' => array_map(fn ($p) => ['display' => $labels->display($key, $p['value'])] + $p, $pending[$key] ?? []),
            ]),
            /** The workbook's formulas, as of today in Damascus. */
            'computed' => [
                'full_name' => $this->fullName(),
                'age' => $access->seesField('birth_date') ? EmployeeComputed::age($this->resource) : null,
                'service_years' => $access->seesFields(...$service) ? EmployeeComputed::serviceYears($this->resource) : null,
                /** The date the service is counted from (the earliest of assignment, appointment, contract signature), to show it as years, months and days. */
                'service_started_on' => $access->seesFields(...$service) ? EmployeeComputed::serviceStartedOn($this->resource) : null,
                /** The date it is counted to: «تاريخ التسريح» if set, otherwise today. */
                'service_ended_on' => $access->seesFields(...$service) ? EmployeeComputed::serviceEndedOn($this->resource) : null,
                'contract_days_left' => $access->seesField('contract_ends_on') ? EmployeeComputed::contractDaysLeft($this->resource) : null,
                'org_unit_path' => $access->seesField('org_unit_id') ? $labels->unitPath($this->org_unit_id) : null,
                'current_work_unit_path' => $access->seesFields('org_unit_id', 'current_work_unit_id') ? $labels->unitPath($this->current_work_unit_id ?? $this->org_unit_id) : null,
                /** «عليه ديون» and «إجمالي الديون المتبقية», from the debts record (D-044); null when the register is hidden (D-058). */
                ...$debts,
                /** Of the 13 attachments («الوثائق والمرفقات»), how many have a current approved file (D-049); of the kinds seen (D-058). */
                'documents_attached' => count(array_filter(DocumentQueries::currentKinds($this->id), fn ($kind) => $access->seesDocument($kind))),
            ],
            /** Null until the file is approved: its values wait in its addition, and nothing is counted yet. */
            'completeness' => $missing === null ? null : (float) $this->completeness,
            /** The banner's «61 / 73»: counted fields filled (null until approved), and counted fields (the unit counts as levels 1 and 2). */
            'completeness_filled' => $missing === null ? null : EmployeeDerived::countedTotal() - $missing->sum(fn ($keys) => count($keys)),
            'completeness_counted' => EmployeeDerived::countedTotal(),
            /** Counted fields still empty, by cycle (those seen, D-058); empty until the file is approved. */
            'missing_fields' => $visibleMissing->map(fn ($keys, $cycle) => [
                'cycle' => $cycle,
                'cycle_label' => Cycle::from($cycle)->label(),
                'count' => count($keys),
                /** @var list<array{key: string, label: string}> */
                'fields' => array_map(fn ($k) => ['key' => $k, 'label' => EmployeeDerived::label($k)], $keys),
            ])->values(),
            'warnings' => $this->isActive() ? array_values(array_filter(EmployeeWarnings::of($this->resource, $reviews),
                fn (array $w) => $access->seesFields(...EmployeeWarnings::fieldsOf($w['code'])))) : [],
            'reviews' => $reviews,
            'pending_change_sets' => $sets->map(fn ($set) => [
                'id' => $set->id,
                'kind' => $set->kind->value,
                'cycle' => $set->cycle?->value,
                'period' => $set->period,
                'needs_identity_review' => $set->needs_identity_review,
                'fields_count' => $set->items->filter(fn ($item) => $access->seesField($item->field))->count(),
                'submitted_by' => new StaffUserSummaryResource($set->submitter),
                'submitted_at' => $set->submitted_at->toIso8601String(),
            ])->values(),
        ];
    }
}
