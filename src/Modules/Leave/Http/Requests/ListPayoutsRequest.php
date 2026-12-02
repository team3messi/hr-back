<?php

declare(strict_types=1);

namespace Modules\Leave\Http\Requests;

use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\Leave\Enums\PayoutStatus;
use Modules\Leave\Policies\LeaveBalancePolicy;

final class ListPayoutsRequest extends ListRequest
{
    public function authorize(): bool
    {
        return Gate::allows(LeaveBalancePolicy::VIEW_PAYOUTS);
    }

    protected function filterRules(): array
    {
        return [
            'status' => ['sometimes', Rule::enum(PayoutStatus::class)],
            'year' => ['sometimes', 'integer', 'between:2000,2100'],
        ];
    }

    public function status(): ?PayoutStatus
    {
        return $this->has('status') ? $this->enum('status', PayoutStatus::class) : null;
    }

    public function year(): ?int
    {
        return $this->has('year') ? $this->integer('year') : null;
    }
}
