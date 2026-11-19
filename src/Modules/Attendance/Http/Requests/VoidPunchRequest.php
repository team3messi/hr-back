<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Modules\Attendance\Policies\AttendanceViewPolicy;

final class VoidPunchRequest extends FormRequest
{
    public function authorize(): bool
    {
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
