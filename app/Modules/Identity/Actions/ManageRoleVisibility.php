<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Audit\Support\AuditTrail;
use App\Modules\Employees\Support\FieldCatalogue;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Identity\Support\DataAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What a data entry role's users cannot see (owner, 2 Dec, D-058): employee fields, whole registers, document kinds.
 * The administrator's (`users.manage`); each list replaces the role's.
 */
final class ManageRoleVisibility
{
    /**
     * @param  list<string>  $fields
     * @param  list<string>  $registers
     * @param  list<string>  $documents
     */
    public function handle(Role $role, array $fields, array $registers, array $documents, StaffUser $actor): Role
    {
        if (! $role->isDataEntry()) {
            throw ValidationException::withMessages(['role' => __('identity.visibility_data_entry_only')]);
        }

        $kept = array_values(array_intersect($fields, DataAccess::ALWAYS_VISIBLE));

        if ($kept !== []) {
            throw ValidationException::withMessages(['hidden_fields' => __('identity.never_hidden', ['field' => FieldCatalogue::get($kept[0])['label']])]);
        }

        $sorted = function (array $values): array {
            $values = array_values(array_unique($values));
            sort($values);

            return $values;
        };

        return DB::transaction(function () use ($role, $fields, $registers, $documents, $actor, $sorted) {
            $role = Role::query()->lockForUpdate()->findOrFail($role->getKey());
            $before = ['hidden_fields' => $role->hidden_fields, 'hidden_registers' => $role->hidden_registers, 'hidden_documents' => $role->hidden_documents];
            $after = ['hidden_fields' => $sorted($fields), 'hidden_registers' => $sorted($registers), 'hidden_documents' => $sorted($documents)];

            if ($before !== $after) {
                $role->forceFill($after)->save();

                AuditTrail::record('access.role_visibility_changed', $actor, ['role' => $role->slug, 'from' => $before, 'to' => $after]);
            }

            return $role;
        });
    }
}
