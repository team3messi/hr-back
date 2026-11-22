<?php

declare(strict_types=1);

use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Contract;
use Modules\Shared\Enums\AuditAction;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

/* M-6 on termination cases: notes never carry the salary; the decider's row view is audited (never the value). */

beforeEach(function () {
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();
    Contract::factory()->create(['employee_id' => $this->w->admin->employee_id, 'type' => 'permanent', 'starts_on' => '2026-01-01', 'ends_on' => null, 'salary' => '2200000']);
});

it('refuses the salary figure in a termination reason and a decision note', function () {
    Sanctum::actingAs($this->w->hr);
    $url = "/api/v1/employees/{$this->w->admin->employee_id}/terminate";
    $this->postJson($url, ['terminated_at' => '2026-11-22', 'termination_reason' => 'Paid 2,200,000'])
        ->assertUnprocessable()->assertJsonValidationErrors('termination_reason');
    $id = $this->postJson($url, ['terminated_at' => '2026-11-22', 'termination_reason' => 'Restructuring'])->assertStatus(202)->json('data.id');

    Sanctum::actingAs($this->w->ceo);
    $this->postJson("/api/v1/termination-requests/{$id}/reject", ['note' => 'No, keeps ٢٢٠٠٠٠٠'])
        ->assertUnprocessable()->assertJsonValidationErrors('note');
    $this->postJson("/api/v1/termination-requests/{$id}/reject", ['note' => 'Not now'])->assertOk();
});

it('shows the salary to the pending request\'s decider only, audits the view, and drops it after the decision', function () {
    Sanctum::actingAs($this->w->hr);
    $id = $this->postJson("/api/v1/employees/{$this->w->admin->employee_id}/terminate", ['terminated_at' => '2026-11-22', 'termination_reason' => 'Restructuring'])->json('data.id');

    Sanctum::actingAs($this->w->ceo);
    expect($this->getJson('/api/v1/termination-requests')->assertOk()->json('data.0.current_salary'))->toBe('2200000.00');
    $audit = DB::table('audit_logs')->where('action', AuditAction::SalaryViewed->value)->where('subject_id', $id)->get();
    expect($audit)->toHaveCount(1)
        ->and($audit->first()->actor_user_id)->toBe($this->w->ceo->id)
        ->and(json_encode($audit->all()))->not->toContain('2200000');

    $this->postJson("/api/v1/termination-requests/{$id}/reject", ['note' => 'Not now'])->assertOk()->assertJsonMissingPath('data.current_salary');
    expect($this->getJson('/api/v1/termination-requests')->json('data.0'))->not->toHaveKey('current_salary');
});
