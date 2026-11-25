<?php

declare(strict_types=1);

use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Contract;
use Modules\Letters\Services\EmployeeLetterValues;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

/*
 * F6: the salary lives on the contract; current_salary = the active contract's salary. Readable by the
 * employee (own) and HR only; keys absent otherwise; salary sort / filter for HR only.
 */

beforeEach(function () {
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();
});

it('validates the salary format and range', function () {
    Sanctum::actingAs($this->w->admin);
    $url = "/api/v1/employees/{$this->w->employee->employee_id}/contracts";

    foreach (['abc', '-1', '1.234', '10000000000'] as $bad) {
        $this->postJson($url, ['type' => 'permanent', 'starts_on' => '2026-01-01', 'salary' => $bad])
            ->assertUnprocessable()->assertJsonValidationErrors('salary');
    }
    $this->postJson($url, ['type' => 'permanent', 'starts_on' => '2026-01-01', 'salary' => '1250000'])
        ->assertCreated()->assertJsonPath('data.salary', '1250000.00');
});

it('current_salary follows the active contract only (null without one, ended and future contracts ignored)', function () {
    $id = $this->w->employee->employee_id;
    Contract::factory()->create(['employee_id' => $id, 'type' => 'fixed_term', 'starts_on' => '2025-01-01', 'ends_on' => '2025-12-31', 'salary' => '900000']);
    Sanctum::actingAs($this->w->admin);

    expect($this->getJson("/api/v1/employees/{$id}")->assertOk()->json())->toHaveKey('data.current_salary')
        ->and($this->getJson("/api/v1/employees/{$id}")->json('data.current_salary'))->toBeNull();

    Contract::factory()->create(['employee_id' => $id, 'type' => 'fixed_term', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'salary' => '1100000']);
    Contract::factory()->create(['employee_id' => $id, 'type' => 'permanent', 'starts_on' => '2027-01-01', 'ends_on' => null, 'salary' => '1500000']);

    expect($this->getJson("/api/v1/employees/{$id}")->json('data.current_salary'))->toBe('1100000.00');
});

it('lets HR sort and filter employees by the active salary; others get 422', function () {
    foreach ([[$this->w->employee, '1000000'], [$this->w->colleague, '3000000']] as [$user, $salary]) {
        Contract::factory()->create(['employee_id' => $user->employee_id, 'type' => 'permanent', 'starts_on' => '2026-01-01', 'ends_on' => null, 'salary' => $salary]);
    }
    Sanctum::actingAs($this->w->admin);

    $desc = $this->getJson('/api/v1/employees?sort=-salary&per_page=100')->assertOk()->json('data');
    expect($desc[0]['id'])->toBe($this->w->colleague->employee_id)
        ->and($this->getJson('/api/v1/employees?sort=salary&per_page=100')->json('data.0.id'))->toBe($this->w->employee->employee_id);

    $ids = collect($this->getJson('/api/v1/employees?salary_min=2000000&salary_max=3000000')->assertOk()->json('data'))->pluck('id')->all();
    expect($ids)->toBe([$this->w->colleague->employee_id]);

    $this->getJson('/api/v1/employees?sort=name')->assertUnprocessable()->assertJsonValidationErrors('sort');

    Sanctum::actingAs($this->w->itManager);
    $this->getJson('/api/v1/employees?salary_max=1')->assertUnprocessable()->assertJsonValidationErrors('salary_max');
    $rows = collect($this->getJson('/api/v1/employees?per_page=100')->assertOk()->json('data'))->keyBy('id');
    expect($rows->has($this->w->employee->employee_id))->toBeTrue()
        ->and($rows->except($this->w->itManager->employee_id)->every(fn (array $row): bool => ! array_key_exists('current_salary', $row)))->toBeTrue()
        ->and($rows->get($this->w->itManager->employee_id))->toHaveKey('current_salary'); // their own row
});

it('an employee sees their own salary but not a colleague\'s contracts', function () {
    $own = Contract::factory()->create(['employee_id' => $this->w->employee->employee_id, 'salary' => '1000000']);
    Sanctum::actingAs($this->w->employee);

    expect($this->getJson("/api/v1/employees/{$this->w->employee->employee_id}/contracts")->assertOk()->json('data.0.salary'))->toBe('1000000.00')
        ->and($own->id)->toBeString();
    $this->getJson("/api/v1/employees/{$this->w->colleague->employee_id}/contracts")->assertNotFound(); // A.18: hidden
});

it('offers no salary placeholder to letter templates', function () {
    expect(app(EmployeeLetterValues::class)->for(CoreWorld::employeeOf($this->w->employee)->load(['department', 'jobTitle'])))
        ->not->toHaveKey('salary')->not->toHaveKey('current_salary');
});
