<?php

declare(strict_types=1);

namespace Modules\Workflow\Policies;

use Modules\Identity\Models\User;
use Modules\Workflow\Models\ApprovalInstanceStep;
use Modules\Workflow\Services\StepAuthority;

final readonly class ApprovalInstanceStepPolicy
{
    public function __construct(private StepAuthority $authority) {}

    /**
     * The assigned manager, their delegate today, or a user with the step's role; never the requester (D3)
     * nor an earlier approver of the request (E1). Whether the step is still pending is checked by the engine (422).
     */
    public function decide(User $user, ApprovalInstanceStep $step): bool
    {
        return $this->authority->actingAs($user, $step) !== null;
    }
}
