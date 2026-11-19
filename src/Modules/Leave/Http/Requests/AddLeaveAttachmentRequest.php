<?php

declare(strict_types=1);

namespace Modules\Leave\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Modules\Leave\Models\LeaveRequest;
use Modules\Requests\Services\AttachmentStore;
use RuntimeException;

final class AddLeaveAttachmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $request = $this->route('leaveRequest');

        return $request instanceof LeaveRequest && Gate::allows('attach', $request);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** PDF/JPG/PNG, max 10 MB. */
            'file' => ['required', ...AttachmentStore::rules()],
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
}
