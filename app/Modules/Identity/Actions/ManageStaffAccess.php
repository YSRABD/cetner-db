<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Audit\Support\AuditTrail;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Identity\Support\AccessInvariants;
use App\Modules\Settings\Models\OrgUnit;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A staff user's one role (with a branch data entry user's unit, D-058), deactivation and reactivation, and a new
 * password for a forgotten one (D-015). Each change keeps someone able to manage users, or is rolled back.
 */
final class ManageStaffAccess
{
    public function setRole(StaffUser $user, Role $role, StaffUser $actor, ?int $unitId = null): StaffUser
    {
        self::guardAdministratorRole($role, $actor);
        $unitId = self::unitFor($role, $unitId);

        return DB::transaction(function () use ($user, $role, $actor, $unitId) {
            $user = StaffUser::query()->with('role')->lockForUpdate()->findOrFail($user->getKey());
            $from = $user->role?->slug;
            $fromUnit = $user->unit_id;

            if ($user->role_id !== $role->getKey() || $user->unit_id !== $unitId) {
                $user->forceFill([
                    'role_id' => $role->getKey(),
                    'role_assigned_by' => $actor->getKey(),
                    'role_assigned_at' => now(),
                    'unit_id' => $unitId,
                ])->save();

                AccessInvariants::ensureSomeoneManagesUsers('role');

                AuditTrail::record('access.role_changed', $actor, [
                    'staff_user_id' => $user->getKey(),
                    'from' => $from,
                    'to' => $role->slug,
                    'from_unit_id' => $fromUnit,
                    'to_unit_id' => $unitId,
                ]);
            }

            $user->forgetPermissions();

            return $user->load('role');
        });
    }

    public function deactivate(StaffUser $user, string $reason, StaffUser $actor): StaffUser
    {
        if ($user->is($actor)) {
            throw ValidationException::withMessages(['user' => __('identity.cannot_deactivate_self')]);
        }

        return DB::transaction(function () use ($user, $reason, $actor) {
            $user = StaffUser::query()->lockForUpdate()->findOrFail($user->getKey());

            if (! $user->is_active) {
                throw ValidationException::withMessages(['user' => __('identity.already_inactive')]);
            }

            $user->forceFill([
                'is_active' => false,
                'deactivated_at' => now(),
                'deactivated_by' => $actor->getKey(),
                'deactivation_reason' => $reason,
            ])->save();

            $tokens = $user->tokens()->delete();
            AccessInvariants::ensureSomeoneManagesUsers('user');

            AuditTrail::record('access.user_deactivated', $actor, [
                'staff_user_id' => $user->getKey(),
                'reason' => $reason,
                'tokens_deleted' => $tokens,
            ]);

            return $user;
        });
    }

    public function activate(StaffUser $user, StaffUser $actor): StaffUser
    {
        return DB::transaction(function () use ($user, $actor) {
            $user = StaffUser::query()->lockForUpdate()->findOrFail($user->getKey());

            if ($user->is_active) {
                throw ValidationException::withMessages(['user' => __('identity.already_active')]);
            }

            $user->forceFill([
                'is_active' => true,
                'deactivated_at' => null,
                'deactivated_by' => null,
                'deactivation_reason' => null,
            ])->save();

            AuditTrail::record('access.user_activated', $actor, ['staff_user_id' => $user->getKey()]);

            return $user;
        });
    }

    /** A forgotten password: set by an administrator; every session of the user ends; the device stays. */
    public function resetPassword(StaffUser $user, string $password, StaffUser $actor): StaffUser
    {
        return DB::transaction(function () use ($user, $password, $actor) {
            $user = StaffUser::query()->lockForUpdate()->findOrFail($user->getKey());
            $user->forceFill(['password' => $password])->save();
            $tokens = $user->tokens()->delete();

            AuditTrail::record('access.password_reset', $actor, [
                'staff_user_id' => $user->getKey(),
                'tokens_deleted' => $tokens,
            ]);

            return $user;
        });
    }

    /** Only the system administrator gives the system administrator's role (no escalation, D-015). */
    /** Move a branch data entry user to another unit (D-058). */
    public function setUnit(StaffUser $user, int $unitId, StaffUser $actor): StaffUser
    {
        return DB::transaction(function () use ($user, $unitId, $actor) {
            $user = StaffUser::query()->with('role')->lockForUpdate()->findOrFail($user->getKey());

            if (! ($user->role?->isBranch() ?? false)) {
                throw ValidationException::withMessages(['unit_id' => __('identity.unit_only_for_branch')]);
            }

            $unitId = self::unitFor($user->role, $unitId);

            if ($user->unit_id !== $unitId) {
                $from = $user->unit_id;
                $user->forceFill(['unit_id' => $unitId])->save();

                AuditTrail::record('access.unit_changed', $actor, ['staff_user_id' => $user->getKey(), 'from_unit_id' => $from, 'to_unit_id' => $unitId]);
            }

            return $user->load('role', 'unit');
        });
    }

    /**
     * The unit a role takes: a branch data entry user needs one that is not archived; the other roles none (D-058).
     *
     * @throws ValidationException
     */
    public static function unitFor(Role $role, ?int $unitId): ?int
    {
        if (! $role->isBranch()) {
            if ($unitId !== null) {
                throw ValidationException::withMessages(['unit_id' => __('identity.unit_only_for_branch')]);
            }

            return null;
        }

        if ($unitId === null) {
            throw ValidationException::withMessages(['unit_id' => __('identity.unit_required')]);
        }

        $unit = OrgUnit::query()->find($unitId);

        if ($unit === null || $unit->isArchived()) {
            throw ValidationException::withMessages(['unit_id' => __('identity.unit_archived')]);
        }

        return $unit->id;
    }

    public static function guardAdministratorRole(Role $role, ?StaffUser $actor): void
    {
        if ($actor !== null && $role->isAdministrator() && ! ($actor->role?->isAdministrator() ?? false)) {
            throw new AuthorizationException(__('identity.admin_role_by_admin_only'));
        }
    }
}
