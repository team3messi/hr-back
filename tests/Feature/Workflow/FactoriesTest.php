<?php

declare(strict_types=1);

use Modules\Workflow\Enums\ApproverKind;
use Modules\Workflow\Enums\RequestType;
use Modules\Workflow\Models\ApprovalChain;
use Modules\Workflow\Models\Delegation;

it('builds a manager → role chain', function () {
    $chain = ApprovalChain::factory()->forType(RequestType::Leave)->managerThenRole('hr')->create();

    expect($chain->steps()->pluck('approver_kind')->all())->toBe([ApproverKind::DepartmentManager, ApproverKind::Role])
        ->and($chain->steps()->where('position', 2)->sole()->approver_role)->toBe('hr')
        ->and($chain->steps()->where('position', 2)->sole()->escalate_after_working_days)->toBeNull();
});

it('builds delegations', function () {
    $delegation = Delegation::factory()->between('2026-12-01', '2026-12-03')->revoked()->create();

    expect($delegation->starts_on->toDateString())->toBe('2026-12-01')
        ->and($delegation->revoked_at)->not->toBeNull()
        ->and($delegation->delegator_employee_id)->not->toBe($delegation->delegate_employee_id);
});
