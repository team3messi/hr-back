<?php

declare(strict_types=1);

use Modules\Custody\Contracts\CustodyRegistry;
use Modules\Custody\Enums\CustodyStatus;
use Modules\Identity\Models\User;

require_once __DIR__.'/CustodyFixtures.php';

beforeEach(function () {
    $this->w = w3CustodyWorld();
});

function w3TypesOf(User $user): array
{
    return $user->notifications()->pluck('type')->all();
}

it('shows HR the employee\'s open personal custody before a termination (K9)', function () {
    w3Custody($this->w->employee->employee, '2');
    $closed = w3Custody($this->w->employee->employee);
    app(CustodyRegistry::class)->close($closed, CustodyStatus::Returned, null, null);
    w3Custody($this->w->it); // shared, not personal

    w3ActingAs($this->w->hr);
    $this->getJson("/api/v1/employees/{$this->w->employee->employee_id}/termination-checks")
        ->assertOk()
        ->assertJsonPath('data.open_custody_count', 1)
        ->assertJsonCount(1, 'data.records');

    foreach ([$this->w->employee, $this->w->manager] as $refused) {
        w3ActingAs($refused);
        $this->getJson("/api/v1/employees/{$this->w->employee->employee_id}/termination-checks")->assertForbidden();
    }
});

it('warns the storekeeper and Administration when an employee with open custody is terminated; the custody stays open', function () {
    $record = w3Custody($this->w->employee->employee, '2');
    w3ActingAs($this->w->hr);

    $this->postJson("/api/v1/employees/{$this->w->employee->employee_id}/terminate", ['terminated_at' => '2026-11-24', 'termination_reason' => 'استقالة'])->assertOk();

    expect(w3TypesOf($this->w->storekeeper))->toBe(['custody.terminated_with_custody'])
        // HR also gets the Phase 11 "clearance opened" notice.
        ->and(collect(w3TypesOf($this->w->admin))->sort()->values()->all())->toBe(['clearance_opened', 'custody.terminated_with_custody'])
        ->and($this->w->admin->notifications()->where('type', 'custody.terminated_with_custody')->first()?->data['url_path'])->toBe("/custody/employees/{$this->w->employee->employee_id}")
        ->and($record->refresh()->status)->toBe(CustodyStatus::Open);
});

it('sends no warning when the terminated employee holds nothing', function () {
    w3ActingAs($this->w->hr);

    $this->postJson("/api/v1/employees/{$this->w->colleague->employee_id}/terminate", ['terminated_at' => '2026-11-24', 'termination_reason' => 'x'])->assertOk();

    expect(w3TypesOf($this->w->storekeeper))->toBe([]);
});
