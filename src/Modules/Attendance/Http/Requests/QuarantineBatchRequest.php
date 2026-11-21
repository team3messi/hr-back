<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use RuntimeException;

/** H-16: release a device's quarantined batch. attendance.manage (HR); own punches are skipped by the action. */
final class QuarantineBatchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permission::AttendanceManage->value) ?? false;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** The device whose buffered punches are released. */
            'device_id' => ['required', 'uuid', Rule::exists('attendance_devices', 'id')],
            /** Why (e.g. "device offline 10–22 Nov"); audited. */
            'reason' => ['required', 'string', 'max:1000'],
            /** Optional narrowing by punch day (Y-m-d, inclusive) or explicit punch ids. */
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            'punch_ids' => ['sometimes', 'array', 'max:5000'],
            'punch_ids.*' => ['uuid', 'distinct'],
        ];
    }

    public function viewer(): User
    {
        $user = $this->user();

        return $user instanceof User ? $user : throw new RuntimeException('Authorized without a user.');
    }

    /** @return list<string>|null */
    public function punchIds(): ?array
    {
        if (! $this->has('punch_ids')) {
            return null;
        }

        return array_values(array_filter($this->array('punch_ids'), is_string(...)));
    }
}
