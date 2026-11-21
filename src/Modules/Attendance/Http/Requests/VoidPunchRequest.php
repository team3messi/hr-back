<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Attendance\Policies\AttendanceViewPolicy;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Shared\Services\OwnRecordGuard;

final class VoidPunchRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $punch = $this->route('punch');

        // G-10 / H-04: never one's own punches (another HR member, or the CEO / Deputy when no other HR exists).
        if ($user instanceof User && $punch instanceof AttendancePunch && $punch->employee_id !== null) {
            return OwnRecordGuard::mayActOn($user, $punch->employee_id, Permission::AttendanceManage);
        }

        return Gate::allows(AttendanceViewPolicy::MANAGE_PUNCHES);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:1000'],
        ];
    }

    public function reason(): string
    {
        return $this->string('reason')->toString();
    }
}
