<?php

declare(strict_types=1);

namespace Modules\Contracts\Services;

use Modules\Contracts\Enums\RenewalStatus;
use Modules\Contracts\Models\ContractRenewalCase;
use Modules\Identity\Models\User;

/**
 * F3 (Phase 10): what the viewer may do NOW on a contract-renewal case, from the same RenewalAccess methods the
 * controller and the actions use plus each action's state rule (M-3: never the body). true ⇔ the route answers 2xx.
 */
final class RenewalAbilities
{
    /** @return array{recommend: bool, decide: bool, inform: bool} */
    public static function for(?User $viewer, ContractRenewalCase $case): array
    {
        if (! $viewer instanceof User) {
            return ['recommend' => false, 'decide' => false, 'inform' => false];
        }

        $access = app(RenewalAccess::class);
        $prepares = $access->canPrepare($viewer, $case);

        return [
            // RecommendRenewal: HR (never the subject), revisable until the decision.
            'recommend' => $prepares && in_array($case->status, [RenewalStatus::AwaitingRecommendation, RenewalStatus::AwaitingDecision], true),
            // DecideRenewal: the case's decider, once HR has recommended.
            'decide' => $case->status === RenewalStatus::AwaitingDecision && $access->canDecide($viewer, $case),
            // InformRenewal: HR, after the decision.
            'inform' => $prepares && $case->status === RenewalStatus::Decided,
        ];
    }
}
