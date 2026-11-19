<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\Attendance\Http\Requests\Concerns\DeviceRules;
use Modules\Attendance\Models\AttendanceDevice;

final class StoreAttendanceDeviceRequest extends FormRequest
{
    use DeviceRules;

    public function authorize(): bool
    {
        return Gate::allows('create', AttendanceDevice::class);
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            /** The device's serial number (Menu → System info → Device info). Unique; cannot be changed later. */
            'serial_number' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/', Rule::unique('attendance_devices', 'serial_number')],
            ...$this->deviceRules(creating: true),
        ];
    }
}
