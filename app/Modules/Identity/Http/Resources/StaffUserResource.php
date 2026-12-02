<?php

namespace App\Modules\Identity\Http\Resources;

use App\Modules\Employees\Support\ValueLabels;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Identity\Support\DataAccess;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin StaffUser
 */
class StaffUserResource extends JsonResource
{
    /** Include the effective permissions (the detail and `me`, not the list). */
    public bool $withPermissions = false;

    public function withPermissions(): static
    {
        $this->withPermissions = true;

        return $this;
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'personal_number' => $this->personal_number,
            'username' => $this->username,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'full_name' => $this->fullName(),
            'is_active' => (bool) $this->is_active,
            'last_login_at' => $this->last_login_at?->toIso8601String(),
            'deactivated_at' => $this->deactivated_at?->toIso8601String(),
            'deactivation_reason' => $this->deactivation_reason,
            'role' => $this->role === null ? null : [
                'slug' => $this->role->slug,
                'label' => $this->role->label_ar,
            ],
            'role_assigned_at' => $this->role_assigned_at?->toIso8601String(),
            /** A branch data entry user's unit (D-058): `{id, name_ar}`, name_ar being its path; null otherwise. */
            'unit' => $this->unit_id === null ? null : [
                'id' => $this->unit_id,
                'name_ar' => (new ValueLabels)->unitPath($this->unit_id),
            ],
            'permissions' => $this->when($this->withPermissions, fn () => $this->permissionSlugs()),
            /**
             * What the user cannot see (D-058), with the detail and `me`: the app leaves these out of its screens.
             *
             * @var array{scoped: bool, hidden_fields: list<string>, hidden_registers: list<string>, hidden_documents: list<string>}
             */
            'data_access' => $this->when($this->withPermissions, function () {
                $access = DataAccess::of($this->resource);

                return [
                    /** Sees only the employees of `unit` and the units under it. */
                    'scoped' => $access->scoped(),
                    'hidden_fields' => $access->hiddenFields(),
                    'hidden_registers' => $access->hiddenRegisters(),
                    'hidden_documents' => $access->hiddenDocuments(),
                ];
            }),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
