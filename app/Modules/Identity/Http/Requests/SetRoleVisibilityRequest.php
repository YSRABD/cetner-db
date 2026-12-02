<?php

namespace App\Modules\Identity\Http\Requests;

use App\Modules\Documents\Support\DocumentCatalogue;
use App\Modules\Employees\Support\FieldCatalogue;
use App\Modules\Records\Enums\RecordType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SetRoleVisibilityRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            /** The employee fields the role's users cannot see (`field-definitions` keys); never the personal number or the three names. */
            'hidden_fields' => ['present', 'array'],
            'hidden_fields.*' => ['string', 'distinct', Rule::in(FieldCatalogue::keys())],
            /** The registers they cannot see at all: movements, attendance, conduct, debts (with its payments). */
            'hidden_registers' => ['present', 'array'],
            'hidden_registers.*' => ['string', 'distinct', Rule::in(array_map(fn (RecordType $t) => $t->value, array_filter(RecordType::cases(), fn ($t) => $t !== RecordType::Payments)))],
            /** The attachments they cannot see (`document-kinds` keys); the conduct records' documents follow the conduct register. */
            'hidden_documents' => ['present', 'array'],
            'hidden_documents.*' => ['string', 'distinct', Rule::in(array_keys(DocumentCatalogue::FILE_KINDS))],
        ];
    }
}
