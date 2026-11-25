<?php

declare(strict_types=1);

use Modules\Custody\Contracts\CustodyRegistry;
use Modules\Custody\Enums\CustodyStatus;
use Modules\Identity\Models\User;

require_once __DIR__.'/CustodyFixtures.php';

beforeEach(function () {
    $this->w = custodyWorld();
});

function notificationTypesOf(User $user): array
{
    return $user->notifications()->pluck('type')->all();
}

it('shows HR the employee\'s open personal custody before a termination (K9)', function () {
    makeCustody($this->w->employee->employee, '2');
    $closed = makeCustody($this->w->employee->employee);
    app(CustodyRegistry::class)->close($closed, CustodyStatus::Returned, null, null);
    makeCustody($this->w->it); // shared, not personal

    actingAsUser($this->w->hr);
    $this->getJson("/api/v1/employees/{$this->w->employee->employee_id}/termination-checks")
        ->assertOk()
        ->assertJsonPath('data.open_custody_count', 1)
        ->assertJsonCount(1, 'data.records');

    foreach ([$this->w->employee, $this->w->manager] as $refused) {
        actingAsUser($refused);
        $this->getJson("/api/v1/employees/{$this->w->employee->employee_id}/termination-checks")->assertForbidden();
    }
});

it('warns the storekeeper and Administration when an employee with open custody is terminated; the custody stays open', function () {
    $record = makeCustody($this->w->employee->employee, '2');
    actingAsUser($this->w->hr);

    $this->postJson("/api/v1/employees/{$this->w->employee->employee_id}/terminate", ['terminated_at' => '2026-11-24', 'termination_reason' => 'استقالة'])->assertOk();

    expect(notificationTypesOf($this->w->storekeeper))->toBe(['custody.terminated_with_custody'])
        // HR also gets the "clearance opened" notice.
        ->and(collect(notificationTypesOf($this->w->admin))->sort()->values()->all())->toBe(['clearance_opened', 'custody.terminated_with_custody'])
        ->and($this->w->admin->notifications()->where('type', 'custody.terminated_with_custody')->first()?->data['url_path'])->toBe("/custody/employees/{$this->w->employee->employee_id}")
        ->and($record->refresh()->status)->toBe(CustodyStatus::Open);
});

it('sends no warning when the terminated employee holds nothing', function () {
    actingAsUser($this->w->hr);

    $this->postJson("/api/v1/employees/{$this->w->colleague->employee_id}/terminate", ['terminated_at' => '2026-11-24', 'termination_reason' => 'x'])->assertOk();

    expect(notificationTypesOf($this->w->storekeeper))->toBe([]);
});
