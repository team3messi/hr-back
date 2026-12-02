<?php

declare(strict_types=1);

namespace Modules\Leave\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Modules\Leave\Models\LeaveYearEndChoice;
use Modules\Leave\Policies\LeaveBalancePolicy;

final class DecidePayoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        $payout = $this->route('payout');

        // Never on one's own payout (G-10 / H-04, OwnRecordGuard).
        return $payout instanceof LeaveYearEndChoice
            && Gate::allows(LeaveBalancePolicy::MANAGE, [$payout->employee]);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** Required to reject. */
            'note' => [$this->routeIs('leave-payouts.reject') ? 'required' : 'nullable', 'string', 'max:2000'],
        ];
    }

    public function note(): ?string
    {
        $note = $this->string('note')->trim()->toString();

        return $note === '' ? null : $note;
    }
}
