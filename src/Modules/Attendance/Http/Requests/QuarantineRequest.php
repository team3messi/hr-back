<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Shared\Http\Requests\Concerns\HasPagination;
use Modules\Shared\Services\OwnRecordGuard;
use RuntimeException;

/**
 * Quarantined device punches (G-04): the list needs attendance.manage; release / void need it too, never on one's
 * own punch (H-04: another HR member, or the CEO / Deputy CEO when no other HR member exists).
 */
final class QuarantineRequest extends FormRequest
{
    use HasPagination;

    public function authorize(): bool
    {
        $user = $this->user();

        if (! $user instanceof User) {
            return false;
        }

        $punch = $this->route('punch');

        if ($punch instanceof AttendancePunch) {
            if ($punch->device !== null && $punch->device->isSetUpBy($user)) {
                return false; // G-46
            }

            return $punch->employee_id === null
                ? $user->can(Permission::AttendanceManage->value)
                : OwnRecordGuard::mayActOn($user, $punch->employee_id, Permission::AttendanceManage);
        }

        return $user->can(Permission::AttendanceManage->value);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        if ($this->route('punch') instanceof AttendancePunch) {
            /** Why it is released or voided (audited). */
            return ['reason' => ['required', 'string', 'max:1000']];
        }

        return [
            ...$this->paginationRules(),
            'device_id' => ['sometimes', 'uuid'],
        ];
    }

    public function viewer(): User
    {
        $user = $this->user();

        return $user instanceof User ? $user : throw new RuntimeException('Authorized without a user.');
    }

    public function reason(): string
    {
        return $this->string('reason')->toString();
    }

    public function deviceId(): ?string
    {
        return $this->filled('device_id') ? $this->string('device_id')->toString() : null;
    }
}
