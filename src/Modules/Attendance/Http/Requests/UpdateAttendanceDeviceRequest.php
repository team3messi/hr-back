<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Validator;
use Modules\Attendance\Http\Requests\Concerns\DeviceRules;
use Modules\Attendance\Models\AttendanceDevice;

final class UpdateAttendanceDeviceRequest extends FormRequest
{
    use DeviceRules;

    public function authorize(): bool
    {
        return Gate::allows('update', AttendanceDevice::class);
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            /** Immutable: register a new device instead. */
            'serial_number' => ['prohibited'],
            ...$this->deviceRules(creating: false),
        ];
    }

    /**
     * A device registered before allow-lists became required must get one with its next change.
     *
     * @return list<\Closure(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $device = $this->route('device');

            if ($device instanceof AttendanceDevice && ($device->allowed_ips ?? []) === [] && ! $this->has('allowed_ips')) {
                $validator->errors()->add('allowed_ips', __('validation.required', ['attribute' => __('validation.attributes.allowed_ips')]));
            }
        }];
    }
}
