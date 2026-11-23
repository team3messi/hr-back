<?php

declare(strict_types=1);

namespace Modules\Recruitment\Http\Requests;

use Closure;
use Illuminate\Http\UploadedFile;
use Modules\Identity\Models\User;
use Modules\Recruitment\Models\Candidate;

/**
 * POST candidates/{id}/cv (R4): HR only; a PDF only (the extension AND the content: it must start with "%PDF-"),
 * at most 10 MB.
 */
final class CandidateCvRequest extends CandidateRequest
{
    public const int MAX_KILOBYTES = 10240;

    protected function allowed(User $user, ?Candidate $candidate): bool
    {
        return $this->access()->manages($user);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /** The CV: PDF only, ≤ 10 MB. */
            'cv' => ['required', 'file', 'mimes:pdf', 'max:'.self::MAX_KILOBYTES, function (string $attribute, mixed $value, Closure $fail): void {
                $path = $value instanceof UploadedFile ? $value->getRealPath() : false;
                $head = is_string($path) && $path !== '' ? file_get_contents($path, false, null, 0, 5) : false;

                if ($head !== '%PDF-') {
                    $fail(__('recruitment.cv_not_pdf'));
                }
            }],
        ];
    }

    public function cv(): UploadedFile
    {
        $file = $this->file('cv');

        abort_unless($file instanceof UploadedFile, 422);

        return $file;
    }
}
