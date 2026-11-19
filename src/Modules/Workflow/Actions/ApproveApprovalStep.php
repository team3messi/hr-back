<?php

declare(strict_types=1);

namespace Modules\Workflow\Actions;

use Modules\Identity\Models\User;
use Modules\Workflow\Models\ApprovalInstance;
use Modules\Workflow\Models\ApprovalInstanceStep;
use Modules\Workflow\Services\ApprovalEngine;

final readonly class ApproveApprovalStep
{
    public function __construct(private ApprovalEngine $engine) {}

    public function handle(ApprovalInstanceStep $step, User $user, ?string $note): ApprovalInstance
    {
        return $this->engine->approve($step, $user, $note);
    }
}
