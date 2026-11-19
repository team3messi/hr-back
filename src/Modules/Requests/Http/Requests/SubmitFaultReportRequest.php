<?php

declare(strict_types=1);

namespace Modules\Requests\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Modules\Requests\Models\FaultReport;
use Modules\Requests\Services\AttachmentStore;

/** Multipart when a photo is sent. */
final class SubmitFaultReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('create', FaultReport::class);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** What is faulty or damaged (free text; a custody item comes in Phase 4). */
            'item_text' => ['required', 'string', 'max:255'],
            'location' => ['sometimes', 'nullable', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:5000'],
            /** Optional (K10): the faulty item from my open custody or my department's shared custody. */
            'custody_record_id' => ['sometimes', 'nullable', 'uuid'],
            /** Optional photo: JPG or PNG, max 10 MB. */
            'photo' => ['sometimes', 'nullable', ...AttachmentStore::rules(AttachmentStore::IMAGE_MIMES)],
        ];
    }

    /** @return array{item_text: string, location: string|null, description: string, custody_record_id: string|null} */
    public function reportData(): array
    {
        return [
            'custody_record_id' => $this->filled('custody_record_id') ? $this->string('custody_record_id')->toString() : null,
            'item_text' => $this->string('item_text')->toString(),
            'location' => $this->filled('location') ? $this->string('location')->toString() : null,
            'description' => $this->string('description')->toString(),
        ];
    }

    public function photo(): ?UploadedFile
    {
        $photo = $this->file('photo');

        return $photo instanceof UploadedFile ? $photo : null;
    }
}
