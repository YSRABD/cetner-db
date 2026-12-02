<?php

namespace App\Modules\Imports\Http\Requests;

use App\Modules\Imports\Enums\ImportSheet;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class RemapImportRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            /**
             * What each unrecognised column is: `{sheet: {column letter: target}}`, e.g.
             * `{"employees": {"J": "field:national_number"}}`; a null target takes a column back.
             *
             * @var array<string, array<string, string|null>>
             */
            'columns' => ['required', 'array', 'min:1'],
            'columns.*' => ['required', 'array', 'min:1'],
            'columns.*.*' => ['nullable', 'string', 'max:60'],
        ];
    }

    /** @return list<callable> */
    public function after(): array
    {
        return [function (Validator $validator) {
            foreach (array_keys((array) $this->input('columns', [])) as $sheet) {
                if (ImportSheet::tryFrom((string) $sheet) === null) {
                    $validator->errors()->add("columns.{$sheet}", __('validation.in', ['attribute' => (string) $sheet]));
                }
            }
        }];
    }
}
