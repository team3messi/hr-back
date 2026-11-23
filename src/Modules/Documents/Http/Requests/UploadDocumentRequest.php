<?php

declare(strict_types=1);

namespace Modules\Documents\Http\Requests;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\Documents\Models\DocumentType;
use Modules\Documents\Models\EmployeeDocument;
use RuntimeException;

/** multipart/form-data upload of one document file. */
final class UploadDocumentRequest extends FormRequest
{
    /** Max upload size in kilobytes (10 MB, Q29). */
    public const int MAX_KB = 10_240;

    public function authorize(): bool
    {
        return Gate::allows('create', [EmployeeDocument::class, $this->route('employee')]);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** An active document type that is not a system type (coded types are produced by the application only, #14). */
            'document_type_id' => [
                'required', 'bail', 'uuid', Rule::exists('document_types', 'id')->where('is_active', true),
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (DocumentType::query()->whereKey($value)->whereNotNull('code')->exists()) {
                        $fail(__('documents.system_type'));
                    }
                },
            ],
            'title' => ['sometimes', 'nullable', 'string', 'max:255'],
            /** PDF, JPG or PNG, max 10 MB. */
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:'.self::MAX_KB],
            /** Y-m-d. Only for types with has_expiry. */
            'expires_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ];
    }

    public function uploadedFile(): UploadedFile
    {
        $file = $this->file('file');

        if (! $file instanceof UploadedFile) {
            throw new RuntimeException('The validated upload is missing.');
        }

        return $file;
    }

    public function optionalString(string $key): ?string
    {
        return $this->filled($key) ? $this->string($key)->toString() : null;
    }
}
