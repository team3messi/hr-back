<?php

declare(strict_types=1);

namespace Modules\Contracts\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Contracts\Enums\RenewalStatus;
use Modules\Contracts\Models\ContractRenewalCase;
use Modules\Identity\Models\User;

/** HR prepares the case: the contract status and its recommendation (renew | not_renew). Can be revised before the decision. */
final class RecommendRenewal
{
    public function handle(ContractRenewalCase $case, User $hr, string $recommendation, ?string $notes): ContractRenewalCase
    {
        return DB::transaction(function () use ($case, $hr, $recommendation, $notes): ContractRenewalCase {
            $locked = ContractRenewalCase::query()->lockForUpdate()->findOrFail($case->id);

            if (! in_array($locked->status, [RenewalStatus::AwaitingRecommendation, RenewalStatus::AwaitingDecision], true)) {
                throw ValidationException::withMessages(['case' => __('contracts.not_open')]);
            }

            $locked->update([
                'hr_recommendation' => $recommendation,
                'hr_notes' => $notes,
                'recommended_by_user_id' => $hr->id,
                'recommended_at' => now(),
                'status' => RenewalStatus::AwaitingDecision,
            ]);

            return $locked;
        });
    }
}
