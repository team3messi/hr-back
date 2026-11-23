<?php

declare(strict_types=1);

namespace Modules\Correspondence\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;
use Modules\Correspondence\Models\Correspondence;
use Modules\Correspondence\Services\CorrespondenceAccess;
use Modules\Correspondence\Services\CorrespondenceAttachments;
use Modules\Identity\Models\User;
use Modules\Requests\Services\AttachmentStore;

/** CO7: HR and the active assignees attach PDF / JPG / PNG (by content, ≤ 10 MB, ≤ 10 per letter). */
final class AttachmentRequest extends LetterRequest
{
    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return ['file' => ['required', ...AttachmentStore::rules(), function (string $attribute, mixed $value, \Closure $fail): void {
            // The extension rule trusts the reported type; the content decides (a disguised file is refused).
            if ($value instanceof UploadedFile && CorrespondenceAttachments::detectedExtension($value) === null) {
                $fail(__('correspondence.file_type'));
            }
        }]];
    }

    protected function allowed(CorrespondenceAccess $access, User $user, Correspondence $letter): bool
    {
        return $access->mayWork($user, $letter);
    }
}
