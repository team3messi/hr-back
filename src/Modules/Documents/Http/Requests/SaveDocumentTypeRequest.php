<?php

declare(strict_types=1);

namespace Modules\Documents\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\Documents\Models\DocumentType;

/** Create (POST) or update (PATCH) a document type. Types are never deleted: deactivate them. */
final class SaveDocumentTypeRequest extends FormRequest
{
    public function authorize(): bool
    {
        $type = $this->route('documentType');

        return $type instanceof DocumentType
            ? Gate::allows('update', $type)
            : Gate::allows('create', DocumentType::class);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $type = $this->route('documentType');
        $required = $type instanceof DocumentType ? 'sometimes' : 'required';

        return [
            'name_ar' => [$required, 'string', 'max:255', Rule::unique('document_types', 'name_ar')->ignore($type instanceof DocumentType ? $type->id : null)],
            'name_en' => ['sometimes', 'nullable', 'string', 'max:255'],
            /** Department managers may see documents of this type (never when is_financial). */
            'visible_to_manager' => ['sometimes', 'boolean'],
            /** Financial documents are never visible to department managers. */
            'is_financial' => ['sometimes', 'boolean'],
            /** Documents of this type may have an expiry date. */
            'has_expiry' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, mixed> */
    public function typeAttributes(): array
    {
        return $this->validated();
    }
}
