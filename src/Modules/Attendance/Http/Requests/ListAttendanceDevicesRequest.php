<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Modules\Attendance\Models\AttendanceDevice;
use Modules\Attendance\Policies\AttendanceDevicePolicy;
use Modules\Identity\Models\User;
use Modules\Shared\Http\Requests\Concerns\HasPagination;

final class ListAttendanceDevicesRequest extends FormRequest
{
    use HasPagination;

    public function authorize(): bool
    {
        return Gate::allows('viewAny', AttendanceDevice::class);
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            /** 1 = active only, 0 = inactive only. */
            'is_active' => ['sometimes', 'boolean'],
            ...$this->paginationRules(),
        ];
    }

    /** The CEO / Deputy approval queue (pending and approvable by them), or null for the full list. */
    public function approvalQueueFor(): ?User
    {
        $user = $this->user();

        return $user instanceof User && AttendanceDevicePolicy::approvalQueueOnly($user) ? $user : null;
    }

    public function activeFilter(): ?bool
    {
        return $this->has('is_active') ? $this->boolean('is_active') : null;
    }
}
