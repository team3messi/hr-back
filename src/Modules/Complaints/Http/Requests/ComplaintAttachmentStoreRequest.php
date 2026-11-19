<?php

declare(strict_types=1);

namespace Modules\Complaints\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Modules\Complaints\Enums\MessageAudience;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Http\Requests\Concerns\InteractsWithVisibleComplaint;
use RuntimeException;

/** multipart/form-data: attach one file to an open complaint (complainant: shared only; handlers: shared or internal). */
final class ComplaintAttachmentStoreRequest extends FormRequest
{
    use InteractsWithVisibleComplaint;

    /** Max upload size in kilobytes (10 MB, same as employee documents). */
    public const int MAX_KB = 10_240;

    public function authorize(): bool
    {
        return $this->authorizeComplaintRoles([ViewerRole::Complainant, ViewerRole::Handler]);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $audiences = $this->viewerRole() === ViewerRole::Handler ? MessageAudience::cases() : [MessageAudience::Shared];

        return [
            /** PDF, JPG or PNG, max 10 MB. Stored encrypted. */
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:'.self::MAX_KB],
            /** `shared` (default) or `internal` (handlers only). */
            'audience' => ['sometimes', Rule::in(array_map(fn (MessageAudience $a): string => $a->value, $audiences))],
            /** Optional: a message of this complaint the file belongs to (same audience). */
            'message_id' => ['sometimes', 'nullable', 'uuid'],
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

    public function audience(): MessageAudience
    {
        return $this->filled('audience') ? $this->enum('audience', MessageAudience::class) ?? MessageAudience::Shared : MessageAudience::Shared;
    }

    public function messageId(): ?string
    {
        return $this->filled('message_id') ? $this->string('message_id')->toString() : null;
    }
}
