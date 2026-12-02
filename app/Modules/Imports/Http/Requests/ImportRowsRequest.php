<?php

namespace App\Modules\Imports\Http\Requests;

use App\Modules\Imports\Enums\ImportSheet;
use App\Modules\Imports\Enums\RowStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ImportRowsRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            /** employees, movements, attendance, conduct, debts; all by default */
            'sheet' => ['nullable', Rule::enum(ImportSheet::class)],
            /** valid, review, invalid, excluded; all by default */
            'status' => ['nullable', Rule::enum(RowStatus::class)],
            /** Rows of this «الرقم الذاتي». */
            'personal_number' => ['nullable', 'string', 'max:50'],
            /** One line of the workbook, as Excel numbers it (feedback item 11). */
            'line' => ['nullable', 'integer', 'min:1'],
            /** The start of «الرقم الذاتي» (Arabic digits too), or part of the row's name (feedback item 11). */
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'between:5,100'],
        ];
    }
}
