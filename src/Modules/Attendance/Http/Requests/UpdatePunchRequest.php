<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use LogicException;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Attendance\Policies\AttendanceViewPolicy;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Shared\Services\OwnRecordGuard;

/** HR changes a punch's time (T5): the old one is voided and a new manual punch added. */
final class UpdatePunchRequest extends FormRequest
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
            /** New local time (Asia/Baghdad), "Y-m-d H:i". Not in the future. */
            'punched_at' => ['required', 'date_format:Y-m-d H:i'],
            'reason' => ['required', 'string', 'max:1000'],
        ];
    }

    public function punchedAt(): CarbonImmutable
    {
        // "|" resets the unspecified fields (seconds) to zero instead of taking them from the current time.
        return CarbonImmutable::createFromFormat('Y-m-d H:i|', $this->string('punched_at')->toString())
            ?: throw new LogicException('punched_at is validated as Y-m-d H:i.');
    }

    public function reason(): string
    {
        return $this->string('reason')->toString();
    }
}
