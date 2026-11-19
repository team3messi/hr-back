<?php

declare(strict_types=1);

namespace Modules\Workflow\Actions;

use Modules\Identity\Models\User;
use Modules\Workflow\Models\ApprovalInstance;
use Modules\Workflow\Models\ApprovalInstanceStep;
use Modules\Workflow\Services\ApprovalEngine;

final readonly class RejectApprovalStep
{
    public function __construct(private ApprovalEngine $engine) {}

    public function handle(ApprovalInstanceStep $step, User $user, string $reason): ApprovalInstance
    {
        return $this->engine->reject($step, $user, $reason);
    }
}
