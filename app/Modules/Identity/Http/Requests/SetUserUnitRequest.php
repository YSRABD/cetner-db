<?php

namespace App\Modules\Identity\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SetUserUnitRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            /** The unit a branch data entry user works on: its employees and those of the units under it. */
            'unit_id' => ['required', 'integer', 'exists:org_units,id'],
        ];
    }
}
