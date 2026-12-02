<?php

namespace App\Modules\Records\Http\Resources;

use App\Modules\Employees\Models\Employee;
use App\Modules\Identity\Http\Resources\StaffUserSummaryResource;
use App\Modules\Records\Actions\DecideRecordChangeSet;
use App\Modules\Records\Models\RecordChangeItem;
use App\Modules\Records\Models\RecordChangeSet;
use App\Modules\Records\Support\RecordCatalogue;
use App\Modules\Records\Support\RecordLabels;
use App\Support\ImportNames;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * A submission of records; with its changes (`items`) when one is shown: each record's approved value beside the
 * proposed one, the record as it was for a removal.
 *
 * @mixin RecordChangeSet
 */
class RecordChangeSetResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $request->user();

        return [
            'id' => $this->id,
            'record_type' => $this->record_type->value,
            'record_type_label' => $this->record_type->label(),
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'items_count' => $this->items_count,
            /** How many employees its changes are about (feedback item 4). */
            'employees_count' => $this->employeesCount(),
            /** The employee, when every change is about the same one; null when they are about several. */
            'employee' => $this->soleEmployee(),
            'note' => $this->note,
            /** The import that wrote it (feedback item 10); null for a change sent from a form. */
            'import_id' => $this->import_id,
            /** That import's workbook, as uploaded. */
            'import_file_name' => ImportNames::fileName($this->import_id),
            'submitted_by' => new StaffUserSummaryResource($this->submitter),
            'submitted_at' => $this->submitted_at->toIso8601String(),
            'self_approved' => $this->self_approved,
            'reviewed_by' => $this->reviewer ? new StaffUserSummaryResource($this->reviewer) : null,
            'reviewed_at' => $this->reviewed_at?->toIso8601String(),
            'review_note' => $this->review_note,
            /** Whether the signed-in user may approve or refuse it now. */
            'can_decide' => $this->isPending() && $user->hasPermission('entries.review') && $this->allowed(fn () => DecideRecordChangeSet::ensureCanDecide($user, $this->resource)),
            'items' => $this->whenLoaded('items', fn () => $this->items($this->resource)),
        ];
    }

    /**
     * @return list<array{position: int, action: string, action_label: string, record_id: string, employee: array{id: string, personal_number: ?string, full_name: ?string}, fields: list<array{field: string, label: string, old_value: string|int|float|null, old_display: ?string, new_value: string|int|float|null, new_display: ?string}>}>
     */
    private function items(RecordChangeSet $set): array
    {
        $type = $set->record_type;
        $labels = (new RecordLabels)->prime($type, $set->items->flatMap(fn (RecordChangeItem $i) => [$i->old_values, $i->new_values]));

        return $set->items->map(function (RecordChangeItem $item) use ($type, $labels) {
            $keys = array_keys(($item->new_values ?? []) + ($item->old_values ?? []));
            $keys = array_values(array_intersect(RecordCatalogue::keys($type), $keys));

            return [
                'position' => $item->position,
                'action' => $item->action->value,
                'action_label' => $item->action->label(),
                'record_id' => $item->record_id,
                'employee' => [
                    'id' => $item->employee_id,
                    'personal_number' => $item->employee?->personal_number,
                    'full_name' => $item->employee?->fullName(),
                ],
                'fields' => array_map(fn (string $key) => [
                    'field' => $key,
                    'label' => RecordCatalogue::label($type, $key),
                    'old_value' => $item->old_values[$key] ?? null,
                    'old_display' => $labels->display($type, $key, $item->old_values[$key] ?? null),
                    'new_value' => $item->new_values[$key] ?? null,
                    'new_display' => $labels->display($type, $key, $item->new_values[$key] ?? null),
                ], $keys),
            ];
        })->values()->all();
    }

    /**
     * For a page of the queue: each set's number of employees and, when one, who (feedback item 4). Two queries
     * for the page, whatever its size. A set shown with its items reads them from there instead.
     *
     * @param  iterable<RecordChangeSet>  $sets
     */
    public static function prepareEmployees(iterable $sets): void
    {
        $sets = collect($sets);

        if ($sets->isEmpty()) {
            return;
        }

        $counts = DB::table('record_change_items')->whereIn('change_set_id', $sets->pluck('id'))
            ->groupBy('change_set_id')
            ->selectRaw('change_set_id, count(DISTINCT employee_id) AS employees, min(employee_id::text) AS employee_id')
            ->get()->keyBy('change_set_id');
        $sole = $counts->where('employees', 1)->pluck('employee_id')->unique()->values();
        $employees = Employee::query()->whereIn('id', $sole)->get(['id', 'personal_number', 'first_name', 'father_name', 'family_name'])->keyBy('id');

        foreach ($sets as $set) {
            $row = $counts->get($set->id);
            $set->setAttribute('employees_count', (int) ($row->employees ?? 0));
            $set->setRelation('soleEmployee', $row !== null && (int) $row->employees === 1 ? $employees->get($row->employee_id) : null);
        }
    }

    private function employeesCount(): int
    {
        return $this->relationLoaded('items')
            ? $this->items->pluck('employee_id')->unique()->count()
            : (int) $this->getAttribute('employees_count');
    }

    /** @return ?array{id: string, personal_number: ?string, full_name: ?string} */
    private function soleEmployee(): ?array
    {
        if ($this->relationLoaded('items')) {
            $employees = $this->items->pluck('employee')->filter()->unique('id');
            $employee = $employees->count() === 1 && $this->employeesCount() === 1 ? $employees->first() : null;
        } else {
            $employee = $this->relationLoaded('soleEmployee') ? $this->getRelation('soleEmployee') : null;
        }

        return $employee === null ? null : [
            'id' => $employee->id,
            'personal_number' => $employee->personal_number,
            'full_name' => $employee->fullName(),
        ];
    }

    private function allowed(callable $check): bool
    {
        try {
            $check();

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
