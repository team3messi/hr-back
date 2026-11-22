<?php

declare(strict_types=1);

namespace Modules\Contracts\Actions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Contracts\Enums\RenewalStatus;
use Modules\Contracts\Events\RenewalNotice;
use Modules\Contracts\Models\ContractRenewalCase;
use Modules\Contracts\Services\RenewalAccess;
use Modules\Identity\Models\User;

/** HR prepares the case: the contract status and its recommendation (renew | not_renew), revisable before the decision; the decider is notified. Never on one's own case. */
final readonly class RecommendRenewal
{
    public function __construct(private RenewalAccess $access) {}

    public function handle(ContractRenewalCase $case, User $hr, string $recommendation, ?string $notes, ?string $proposedSalary = null): ContractRenewalCase
    {
        return DB::transaction(function () use ($case, $hr, $recommendation, $notes, $proposedSalary): ContractRenewalCase {
            $locked = ContractRenewalCase::query()->lockForUpdate()->findOrFail($case->id);

            if (! $this->access->canPrepare($hr, $locked)) {
                throw new AuthorizationException;
            }

            if (! in_array($locked->status, [RenewalStatus::AwaitingRecommendation, RenewalStatus::AwaitingDecision], true)) {
                throw ValidationException::withMessages(['case' => __('contracts.not_open')]);
            }

            $locked->update([
                'hr_recommendation' => $recommendation,
                'hr_notes' => $notes,
                'proposed_salary' => $proposedSalary, // a revision replaces it, like the notes
                'recommended_by_user_id' => $hr->id,
                'recommended_at' => now(),
                'status' => RenewalStatus::AwaitingDecision,
            ]);
            RenewalNotice::dispatch($locked->id, 'recommended');

            return $locked;
        });
    }
}
