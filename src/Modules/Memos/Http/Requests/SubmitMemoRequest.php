<?php

declare(strict_types=1);

namespace Modules\Memos\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Memos\Enums\MemoType;
use Modules\Memos\Policies\MemoPolicy;
use Modules\Requests\Services\AttachmentStore;

/** Submit a memo (multipart with attachments). Unknown / malformed employee_id → 403 (authorized first). */
final class SubmitMemoRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $employee = $this->targetEmployee();

        return $user instanceof User && $employee instanceof Employee && app(MemoPolicy::class)->submitFor($user, $employee);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'employee_id' => ['sometimes', 'uuid'],
            /** leave | problem */
            'type' => ['required', Rule::enum(MemoType::class)],
            'subject' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:10000'],
            /** Leave memos: the leave type and dates (hourly: same day + times). */
            'leave_type_id' => ['required_if:type,leave', 'nullable', 'uuid'],
            'starts_on' => ['required_if:type,leave', 'nullable', 'date_format:Y-m-d'],
            'ends_on' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'starts_at' => ['sometimes', 'nullable', 'date_format:H:i'],
            'ends_at' => ['sometimes', 'nullable', 'date_format:H:i'],
            'attachments' => ['sometimes', 'array', 'max:5'],
            'attachments.*' => AttachmentStore::rules(),
        ];
    }

    public function targetEmployee(): ?Employee
    {
        $id = $this->input('employee_id');
        $user = $this->user();

        if ($id === null || $id === '') {
            return $user instanceof User ? $user->employee : null;
        }

        return is_string($id) && Str::isUuid($id) ? Employee::query()->find($id) : null;
    }

    public function memoType(): MemoType
    {
        return MemoType::from($this->string('type')->toString());
    }

    /** @return array{leave_type_id: string|null, starts_on: string|null, ends_on: string|null, starts_at: string|null, ends_at: string|null} */
    public function leave(): array
    {
        $value = fn (string $key): ?string => $this->filled($key) ? $this->string($key)->toString() : null;

        return [
            'leave_type_id' => $value('leave_type_id'),
            'starts_on' => $value('starts_on'),
            'ends_on' => $value('ends_on'),
            'starts_at' => $value('starts_at'),
            'ends_at' => $value('ends_at'),
        ];
    }

    /** @return list<UploadedFile> */
    public function files(): array
    {
        return array_values(array_filter((array) $this->file('attachments', []), fn ($f): bool => $f instanceof UploadedFile));
    }
}
