<?php

namespace App\Modules\Identity\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SetUserRoleRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            /** The role's slug: data_entry (central), branch_data_entry, supervisor, general_manager or system_admin. */
            'role' => ['required', 'string', 'exists:roles,slug'],
            /** A branch data entry user's unit (required for that role, refused for the others, D-058). */
            'unit_id' => ['nullable', 'integer', 'exists:org_units,id'],
        ];
    }
}
