<?php

namespace App\Modules\Identity\Enums;

/**
 * The roles of the system (D-006). Each staff user holds one. Their permissions are data that the
 * administrator edits (D-015); the defaults are RolesAndPermissionsSeeder's.
 */
enum StaffRole: string
{
    /**
     * Central data entry: update every employee's file and records; add no employee (owner, 2 Dec, D-058). What the
     * role cannot see is the administrator's to set (hidden fields, registers, documents).
     */
    case DataEntry = 'data_entry';

    /** Branch data entry: as central data entry, for the employees of one unit and the units under it (D-058). */
    case BranchDataEntry = 'branch_data_entry';

    /** Reviews and approves the data entry employees' entries; manages the settings with the administrator (D-023). */
    case Supervisor = 'supervisor';

    /** Views everything, changes nothing: takes read-only permissions only. */
    case GeneralManager = 'general_manager';

    /** Holds every permission, always (computed, not stored, not editable). */
    case SystemAdmin = 'system_admin';

    public function label(): string
    {
        return match ($this) {
            self::DataEntry => 'مدخل بيانات مركزي',
            self::BranchDataEntry => 'مدخل بيانات فرع',
            self::Supervisor => 'المدقق',
            self::GeneralManager => 'المدير العام',
            self::SystemAdmin => 'مدير النظام',
        };
    }

    /** The roles whose users the administrator can hide data from (D-058). */
    public function isDataEntry(): bool
    {
        return $this === self::DataEntry || $this === self::BranchDataEntry;
    }
}
