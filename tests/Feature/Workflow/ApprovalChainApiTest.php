<?php

declare(strict_types=1);

use Laravel\Sanctum\Sanctum;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;
use Modules\Workflow\Enums\RequestType;
use Modules\Workflow\Models\ApprovalChain;
use Modules\Workflow\Models\ApprovalChainStep;
use Tests\Feature\Workflow\Support\TestRequest;
use Tests\Feature\Workflow\Support\World;

beforeEach(function () {
    $this->w = World::build();
    $this->chain = ApprovalChain::query()->where('request_type', 'leave')->sole();
});

it('lets Administration list and show the chains with their steps', function () {
    Sanctum::actingAs($this->w->admin);

    $this->getJson('/api/v1/approval-chains')->assertOk()->assertJsonCount(5, 'data')
        ->assertJsonPath('data.0.request_type', 'administrative_need')
        ->assertJsonPath('data.1.steps.1.approver_role', 'hr');

    $this->getJson("/api/v1/approval-chains/{$this->chain->id}")->assertOk()
        ->assertJsonPath('data.steps.0.approver_kind', 'department_manager')
        ->assertJsonPath('data.steps.0.escalate_after_working_days', 3);
});

it('forbids everyone without approval_chains.manage', function (string $who) {
    Sanctum::actingAs($who === 'storekeeper' ? tap(World::user($this->w->employee))->assignRole('storekeeper') : World::user($this->w->employee));

    $this->getJson('/api/v1/approval-chains')->assertForbidden();
    $this->getJson("/api/v1/approval-chains/{$this->chain->id}")->assertForbidden();
    $this->patchJson("/api/v1/approval-chains/{$this->chain->id}", ['is_active' => false])->assertForbidden();
    $this->putJson("/api/v1/approval-chains/{$this->chain->id}/steps", ['steps' => []])->assertForbidden();
})->with(['storekeeper', 'employee']);

it('renames and deactivates a chain (audited)', function () {
    Sanctum::actingAs($this->w->admin);

    $this->patchJson("/api/v1/approval-chains/{$this->chain->id}", ['name_en' => 'Leave flow', 'is_active' => false])
        ->assertOk()->assertJsonPath('data.name_en', 'Leave flow')->assertJsonPath('data.is_active', false);

    expect(AuditLog::query()->where('action', AuditAction::Updated)->where('subject_id', $this->chain->id)->exists())->toBeTrue();
});

it('replaces the steps (audited) without changing submitted requests (D1)', function () {
    TestRequest::$type = RequestType::Leave;
    $instance = World::submit($this->w->employee);
    Sanctum::actingAs($this->w->admin);

    $this->putJson("/api/v1/approval-chains/{$this->chain->id}/steps", ['steps' => [
        ['approver_kind' => 'department_manager', 'label_ar' => 'المدير', 'reminder_after_working_days' => 1, 'escalate_after_working_days' => 2],
        ['approver_kind' => 'role', 'approver_role' => 'hr', 'label_ar' => 'الموارد', 'label_en' => 'HR'],
        ['approver_kind' => 'role', 'approver_role' => 'hr', 'label_ar' => 'تدقيق الموارد البشرية'],
    ]])
        ->assertOk()
        ->assertJsonCount(3, 'data.steps')
        ->assertJsonPath('data.steps.2.position', 3)
        ->assertJsonPath('data.steps.2.approver_role', 'hr')
        ->assertJsonPath('data.steps.0.escalate_after_working_days', 2);

    expect($instance->steps()->count())->toBe(2)
        ->and(ApprovalChainStep::query()->where('approval_chain_id', $this->chain->id)->count())->toBe(3)
        ->and(AuditLog::query()->where('action', AuditAction::Created)->where('subject_type', ApprovalChainStep::class)->count())->toBe(3)
        ->and(AuditLog::query()->where('action', AuditAction::Deleted)->where('subject_type', ApprovalChainStep::class)->count())->toBe(2);

    expect(World::submit($this->w->employee)->steps()->count())->toBe(3);
});

it('validates the steps', function (array $steps, string $error) {
    Sanctum::actingAs($this->w->admin);

    $this->putJson("/api/v1/approval-chains/{$this->chain->id}/steps", ['steps' => $steps])
        ->assertUnprocessable()->assertJsonValidationErrors($error);
})->with([
    'no steps' => [[], 'steps'],
    'unknown kind' => [[['approver_kind' => 'boss', 'label_ar' => 'x']], 'steps.0.approver_kind'],
    'role step without role' => [[['approver_kind' => 'role', 'label_ar' => 'x']], 'steps.0.approver_role'],
    'employee role' => [[['approver_kind' => 'role', 'approver_role' => 'employee', 'label_ar' => 'x']], 'steps.0.approver_role'],
    'manager step with a role' => [[['approver_kind' => 'department_manager', 'approver_role' => 'hr', 'label_ar' => 'x']], 'steps.0.approver_role'],
    'escalation on a role step' => [[['approver_kind' => 'role', 'approver_role' => 'hr', 'label_ar' => 'x', 'escalate_after_working_days' => 3]], 'steps.0.escalate_after_working_days'],
    'missing label' => [[['approver_kind' => 'department_manager']], 'steps.0.label_ar'],
]);
