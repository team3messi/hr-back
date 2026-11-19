<?php

declare(strict_types=1);

namespace Modules\Leave\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Modules\Leave\Models\LeaveRequest;

final class WithdrawLeaveRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        $request = $this->route('leaveRequest');

        return $request instanceof LeaveRequest && Gate::allows('withdraw', $request);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** Optional note shown on the timeline. */
            'reason' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }

    public function optionalReason(): ?string
    {
        return $this->filled('reason') ? $this->string('reason')->toString() : null;
    }
}
