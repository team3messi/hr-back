<?php

declare(strict_types=1);

namespace Modules\Training\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Modules\Identity\Models\User;
use Modules\Requests\Services\AttachmentStore;
use Modules\Training\Models\Training;

/**
 * POST trainings (T1, T2, T7). authorize() first: an employee_id other than one's own needs training.manage (a head
 * never submits for its employees: 403). Certificate PDF / JPG / PNG by content, ≤ 10 MB; hours 0.5–500; end ≥ start.
 */
final class SubmitTrainingRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $employeeId = $this->input('employee_id');

        return $user instanceof User && $user->can('createFor', [Training::class, is_string($employeeId) && $employeeId !== '' ? $employeeId : null]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'course_name' => ['required', 'string', 'max:255'],
            'provider' => ['required', 'string', 'max:255'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            /** On or after starts_on; past dates, or future for a booked course (T7). */
            'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            /** 0.5 – 500, one decimal at most (T7). */
            'hours' => ['required', 'numeric', 'decimal:0,1', 'min:0.5', 'max:500'],
            /** PDF / JPG / PNG ≤ 10 MB, checked by content (T2). */
            'certificate' => ['sometimes', 'nullable', ...AttachmentStore::rules(), $this->realContent(...)],
            /** HR only: the employee the training is for (default: the caller). */
            'employee_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('employees', 'id')->whereNull('deleted_at')],
        ];
    }

    /**
     * T2 "by content": the file's own first bytes must be a PDF, PNG or JPEG signature, whatever its name or the MIME
     * type the client claims.
     */
    private function realContent(string $attribute, mixed $value, Closure $fail): void
    {
        $path = $value instanceof UploadedFile ? $value->getRealPath() : false;
        $head = $path === false ? false : file_get_contents($path, length: 8);

        if (! is_string($head) || ! (str_starts_with($head, '%PDF-') || str_starts_with($head, "\x89PNG\r\n\x1a\n") || str_starts_with($head, "\xFF\xD8\xFF"))) {
            $fail(__('training.certificate_content'));
        }
    }

    /** @return array{course_name: string, provider: string, starts_on: string, ends_on: string, hours: string} */
    public function fields(): array
    {
        return [
            'course_name' => trim($this->string('course_name')->toString()),
            'provider' => trim($this->string('provider')->toString()),
            'starts_on' => $this->string('starts_on')->toString(),
            'ends_on' => $this->string('ends_on')->toString(),
            'hours' => $this->string('hours')->toString(),
        ];
    }

    public function employeeId(User $user): string
    {
        $employeeId = $this->input('employee_id');

        return is_string($employeeId) && $employeeId !== '' ? $employeeId : (string) $user->employee_id;
    }

    public function certificate(): ?UploadedFile
    {
        $file = $this->file('certificate');

        return $file instanceof UploadedFile ? $file : null;
    }
}
