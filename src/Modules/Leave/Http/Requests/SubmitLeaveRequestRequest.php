<?php

declare(strict_types=1);

namespace Modules\Leave\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;
use Modules\Requests\Services\AttachmentStore;

/** multipart/form-data (with attachments) or JSON. */
final class SubmitLeaveRequestRequest extends LeaveSpecRequest
{
    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            /** Visible to the employee, HR and Administration; hidden from managers for sick / maternity (E5). */
            'reason' => ['sometimes', 'nullable', 'string', 'max:2000'],
            /** Supporting documents (PDF/JPG/PNG, max 10 MB each). Required at submission for maternity. */
            'attachments' => ['sometimes', 'array', 'max:5'],
            'attachments.*' => AttachmentStore::rules(),
        ];
    }

    public function optionalReason(): ?string
    {
        return $this->filled('reason') ? $this->string('reason')->toString() : null;
    }

    /** @return list<UploadedFile> */
    public function uploadedFiles(): array
    {
        $files = $this->file('attachments', []);

        return is_array($files) ? array_values($files) : [];
    }
}
