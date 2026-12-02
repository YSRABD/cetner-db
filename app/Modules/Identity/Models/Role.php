<?php

namespace App\Modules\Identity\Models;

use App\Modules\Identity\Enums\StaffRole;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $slug
 * @property string $label_ar
 * @property list<string> $hidden_fields
 * @property list<string> $hidden_registers
 * @property list<string> $hidden_documents
 */
class Role extends Model
{
    protected $fillable = ['slug', 'label_ar'];

    protected function casts(): array
    {
        return [
            'hidden_fields' => 'array',
            'hidden_registers' => 'array',
            'hidden_documents' => 'array',
        ];
    }

    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class)->orderBy('slug');
    }

    public function users(): HasMany
    {
        return $this->hasMany(StaffUser::class);
    }

    public function enum(): ?StaffRole
    {
        return StaffRole::tryFrom($this->slug);
    }

    /** The administrator's role holds every permission and stores none. */
    public function isAdministrator(): bool
    {
        return $this->slug === StaffRole::SystemAdmin->value;
    }

    /** One of the two data entry roles, whose users can be kept from some data (D-058). */
    public function isDataEntry(): bool
    {
        return (bool) $this->enum()?->isDataEntry();
    }

    /** The branch data entry role: its users see one unit's employees (D-058). */
    public function isBranch(): bool
    {
        return $this->slug === StaffRole::BranchDataEntry->value;
    }

    /** The general manager's role takes read-only permissions only. */
    public function isReadOnly(): bool
    {
        return $this->slug === StaffRole::GeneralManager->value;
    }

    /** @return list<string> */
    public function permissionSlugs(): array
    {
        if ($this->isAdministrator()) {
            return Permission::query()->orderBy('slug')->pluck('slug')->all();
        }

        return $this->permissions->pluck('slug')->values()->all();
    }
}
