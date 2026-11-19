<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Modules\Attendance\Services\Import\ImportFormat;
use Modules\Identity\Enums\Permission;
use RuntimeException;

/** multipart/form-data upload of one attendance file (T8). Requires `attendance.manage`. */
final class ImportAttendanceFileRequest extends FormRequest
{
    /** Max upload size in kilobytes (5 MB). */
    public const int MAX_KB = 5_120;

    public function authorize(): bool
    {
        return $this->user()?->can(Permission::AttendanceManage->value) ?? false;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** ZKTeco attlog (tab-separated) or CSV (`fingerprint_id,punched_at`), max 5 MB. Times are Asia/Baghdad. */
            'file' => ['required', 'file', 'max:'.self::MAX_KB],
            /** `attlog` or `csv`; detected from the first line when omitted. */
            'format' => ['sometimes', 'nullable', Rule::enum(ImportFormat::class)],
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

    public function importFormat(): ?ImportFormat
    {
        return $this->filled('format') ? $this->enum('format', ImportFormat::class) : null;
    }
}
