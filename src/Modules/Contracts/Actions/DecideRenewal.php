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

/** The Deputy CEO (or the CEO for a Deputy CEO's case) decides renew / not renew after HR's recommendation (once; never the subject); audited (no note text); HR is notified to inform the employee. */
final readonly class DecideRenewal
{
    public function __construct(private RenewalAccess $access) {}

    public function handle(ContractRenewalCase $case, User $admin, string $decision, ?string $note): ContractRenewalCase
    {
        return DB::transaction(function () use ($case, $admin, $decision, $note): ContractRenewalCase {
            $locked = ContractRenewalCase::query()->lockForUpdate()->findOrFail($case->id);

            if (! $this->access->canDecide($admin, $locked)) {
                throw new AuthorizationException;
            }

            if ($locked->status !== RenewalStatus::AwaitingDecision) {
                throw ValidationException::withMessages(['case' => __('contracts.not_awaiting_decision')]);
            }

            $locked->update([
                'decision' => $decision,
                'decision_note' => $note,
                'decided_by_user_id' => $admin->id,
                'decided_at' => now(),
                'status' => RenewalStatus::Decided,
            ]);
            RenewalNotice::dispatch($locked->id, 'decided');

            return $locked;
        });
    }
}
