<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Contract;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;

require_once __DIR__.'/Support/helpers.php';

/* F5: GET contracts (HR only) (beyond the security specs). */
beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->travelTo('2026-11-19 10:00:00');
    $e = Employee::factory()->create();
    $this->active = Contract::factory()->create(['employee_id' => $e->id, 'type' => 'fixed_term', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'salary' => '900000.00']);
    $this->ended = Contract::factory()->create(['employee_id' => $e->id, 'type' => 'fixed_term', 'starts_on' => '2025-01-01', 'ends_on' => '2025-12-31', 'salary' => '800000.00']);
    $this->upcoming = Contract::factory()->create(['employee_id' => Employee::factory()->create()->id, 'type' => 'permanent', 'starts_on' => '2027-01-01', 'ends_on' => null, 'salary' => null]);
    Sanctum::actingAs(userWithRoles([Role::Hr]));
});

it('filters by status, ends_before and employment type, soonest end first', function () {
    $ids = fn (string $q): array => collect($this->getJson("/api/v1/contracts?{$q}")->assertOk()->json('data'))->pluck('id')->all();

    expect($ids(''))->toBe([$this->ended->id, $this->active->id, $this->upcoming->id])
        ->and($ids('status=active'))->toBe([$this->active->id])
        ->and($ids('status=ended'))->toBe([$this->ended->id])
        ->and($ids('status=upcoming'))->toBe([$this->upcoming->id])
        ->and($ids('ends_before=2026-12-31'))->toBe([$this->ended->id])
        ->and($ids('employment_type=permanent'))->toBe([$this->upcoming->id]);

    $this->getJson('/api/v1/contracts?status=expired')->assertUnprocessable()->assertJsonValidationErrors('status');
});

it('sorts and filters by salary for HR, salaries missing last', function () {
    $ids = fn (string $q): array => collect($this->getJson("/api/v1/contracts?{$q}")->assertOk()->json('data'))->pluck('id')->all();

    expect($ids('sort=salary'))->toBe([$this->ended->id, $this->active->id, $this->upcoming->id])
        ->and($ids('sort=-salary'))->toBe([$this->active->id, $this->ended->id, $this->upcoming->id])
        ->and($ids('salary_min=850000'))->toBe([$this->active->id]);
});
