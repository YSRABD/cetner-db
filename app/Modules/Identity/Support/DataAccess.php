<?php

namespace App\Modules\Identity\Support;

use App\Modules\Documents\Support\DocumentCatalogue;
use App\Modules\Employees\Models\Employee;
use App\Modules\Employees\Support\EmployeeQuery;
use App\Modules\Employees\Support\FieldCatalogue;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Records\Enums\RecordType;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * What a staff user may see of the employees' data (owner, 2 Dec, D-058). Everybody sees everything, except the
 * two data entry roles:
 *  - the branch data entry user sees the employees of their unit and the units under it, by the file's
 *    «جهة العمل» (`employees.org_unit_id`); a file outside it, or not yet approved, does not exist for them (404);
 *  - each data entry role hides the fields, registers and document kinds its `hidden_*` lists name (the
 *    administrator's). A hidden field is left out of what they read and refused in what they send.
 * Who the file is about (the personal number and the three names) is never hidden.
 */
final class DataAccess
{
    /** Never hidden: a file is found and named by them. */
    public const ALWAYS_VISIBLE = ['personal_number', 'first_name', 'father_name', 'family_name'];

    /** @var list<int>|null */
    private ?array $units = null;

    /**
     * @param  list<string>  $hiddenFields
     * @param  list<string>  $hiddenRegisters
     * @param  list<string>  $hiddenDocuments
     */
    private function __construct(
        private readonly bool $scoped,
        private readonly ?int $unitId,
        private readonly array $hiddenFields,
        private readonly array $hiddenRegisters,
        private readonly array $hiddenDocuments,
    ) {}

    /** Sees everything: the console, the system, every role but data entry. */
    public static function everything(): self
    {
        return new self(false, null, [], [], []);
    }

    public static function of(?StaffUser $user): self
    {
        $role = $user?->role;

        if ($user === null || $role === null || ! $role->isDataEntry()) {
            return self::everything();
        }

        return new self(
            $role->isBranch(),
            $user->unit_id,
            array_values(array_diff($role->hidden_fields ?? [], self::ALWAYS_VISIBLE)),
            array_values($role->hidden_registers ?? []),
            array_values($role->hidden_documents ?? []),
        );
    }

    /** The signed-in user's, once per request. */
    public static function current(): self
    {
        $request = app()->bound('request') ? request() : null;
        $user = $request?->user();

        if (! $user instanceof StaffUser) {
            return self::everything();
        }

        $key = self::class.'|'.$user->getKey();

        if (! $request->attributes->has($key)) {
            $request->attributes->set($key, self::of($user));
        }

        return $request->attributes->get($key);
    }

    /** Kept from anything at all. */
    public function restricted(): bool
    {
        return $this->scoped || $this->hiddenFields !== [] || $this->hiddenRegisters !== [] || $this->hiddenDocuments !== [];
    }

    /** Limited to one unit's employees. */
    public function scoped(): bool
    {
        return $this->scoped;
    }

    public function unitId(): ?int
    {
        return $this->unitId;
    }

    /** @return list<int>|null the units whose employees are seen; null for all. Empty for a branch user without a unit. */
    public function unitIds(): ?array
    {
        if (! $this->scoped) {
            return null;
        }

        return $this->units ??= $this->unitId === null ? [] : EmployeeQuery::unitAndBelow($this->unitId);
    }

    /** @return list<string> */
    public function hiddenFields(): array
    {
        return $this->hiddenFields;
    }

    /** @return list<string> */
    public function hiddenRegisters(): array
    {
        return $this->hiddenRegisters;
    }

    /** @return list<string> the document kinds hidden, the conduct records' documents with their register */
    public function hiddenDocuments(): array
    {
        return array_values(array_unique(array_merge(
            $this->hiddenDocuments,
            $this->seesRegister(RecordType::Conduct) ? [] : [DocumentCatalogue::CONDUCT],
        )));
    }

    public function seesField(string $field): bool
    {
        return ! in_array($field, $this->hiddenFields, true);
    }

    /** Any of them hidden hides what is made of them. */
    public function seesFields(string ...$fields): bool
    {
        return array_intersect($fields, $this->hiddenFields) === [];
    }

    /** A debt's payments are the debts register's. */
    public function seesRegister(RecordType|string $type): bool
    {
        $type = $type instanceof RecordType ? $type->value : $type;

        return ! in_array($type === RecordType::Payments->value ? RecordType::Debts->value : $type, $this->hiddenRegisters, true);
    }

    public function seesDocument(string $kind): bool
    {
        return ! in_array($kind, $this->hiddenDocuments(), true);
    }

    public function seesUnit(?int $unitId): bool
    {
        return ! $this->scoped || ($unitId !== null && in_array($unitId, $this->unitIds(), true));
    }

    public function seesEmployee(?Employee $employee): bool
    {
        return $employee !== null && (! $this->scoped || ($employee->isActive() && $this->seesUnit($employee->org_unit_id)));
    }

    /**
     * Limit a query of `employees` to the files seen.
     *
     * @template T of \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder
     *
     * @param  T  $query
     * @return T
     */
    public function limitEmployees($query, string $unitColumn = 'employees.org_unit_id')
    {
        return $this->scoped ? $query->whereIn($unitColumn, $this->unitIds() ?: [0]) : $query;
    }

    /**
     * Limit a query whose rows name an employee to those about the files seen.
     *
     * @template T of \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder
     *
     * @param  T  $query
     * @return T
     */
    public function limitByEmployee($query, string $employeeColumn)
    {
        return $this->scoped
            ? $query->whereIn($employeeColumn, Employee::query()->select('id')->whereIn('org_unit_id', $this->unitIds() ?: [0]))
            : $query;
    }

    /**
     * Keep only the rows about files outside what is seen (to refuse what touches any): none when unscoped.
     *
     * @template T of \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder
     *
     * @param  T  $query
     * @return T
     */
    public function outside($query, string $employeeColumn)
    {
        return $this->scoped
            ? $query->whereNotIn($employeeColumn, Employee::query()->select('id')->whereIn('org_unit_id', $this->unitIds() ?: [0]))
            : $query->whereRaw('false');
    }

    /** A file outside what is seen does not exist (the guide: the same answer for "not found" and "not yours"). */
    public function ensureEmployee(?Employee $employee): void
    {
        if (! $this->seesEmployee($employee)) {
            throw new NotFoundHttpException;
        }
    }

    public function ensureRegister(RecordType|string $type): void
    {
        if (! $this->seesRegister($type)) {
            throw new NotFoundHttpException;
        }
    }

    public function ensureDocument(string $kind): void
    {
        if (! $this->seesDocument($kind)) {
            throw new NotFoundHttpException;
        }
    }

    /**
     * Refuse values of hidden fields, each named.
     *
     * @param  list<string>  $fields
     */
    public function ensureFields(array $fields, string $prefix = 'values.'): void
    {
        $hidden = array_values(array_intersect($fields, $this->hiddenFields));

        if ($hidden !== []) {
            throw ValidationException::withMessages(array_combine(
                array_map(fn ($f) => $prefix.$f, $hidden),
                array_map(fn ($f) => __('identity.field_hidden', ['field' => FieldCatalogue::get($f)['label']]), $hidden),
            ));
        }
    }

    /** A unit given in a change (the file's «جهة العمل», a movement's new unit) must be within the branch. */
    public function ensureUnit(?int $unitId, string $key): void
    {
        if ($unitId !== null && ! $this->seesUnit($unitId)) {
            throw ValidationException::withMessages([$key => __('identity.unit_outside_branch')]);
        }
    }
}
