<?php

declare(strict_types=1);

namespace Modules\Store\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Modules\Requests\Services\AttachmentStore;
use Modules\Store\Models\Handover;
use RuntimeException;

final class HandoverScanRequest extends StoreFormRequest
{
    public function authorize(): bool
    {
        $handover = $this->route('handover');

        return $handover instanceof Handover && Gate::allows('attach', $handover);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return ['file' => ['required', ...AttachmentStore::rules()]];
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
