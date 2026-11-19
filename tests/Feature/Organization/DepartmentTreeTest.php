<?php

declare(strict_types=1);

use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;

it('returns a department and all its descendants as its subtree', function () {
    $it = Department::factory()->create();
    $support = Department::factory()->childOf($it)->create();
    $helpdesk = Department::factory()->childOf($support)->create();
    $other = Department::factory()->create();

    expect($it->subtreeIds())->toEqualCanonicalizing([$it->id, $support->id, $helpdesk->id])
        ->and($support->subtreeIds())->toEqualCanonicalizing([$support->id, $helpdesk->id])
        ->and($it->subtreeIds())->not->toContain($other->id);
});

it('gives a manager rights over the whole subtree, but not over other departments or themselves', function () {
    $it = Department::factory()->create();
    $support = Department::factory()->childOf($it)->create();
    $finance = Department::factory()->create();

    $manager = Employee::factory()->inDepartment($it)->create();
    $it->update(['manager_employee_id' => $manager->id]);

    $inIt = Employee::factory()->inDepartment($it)->create();
    $inSupport = Employee::factory()->inDepartment($support)->create();
    $inFinance = Employee::factory()->inDepartment($finance)->create();

    expect($manager->isManagerOf($inIt))->toBeTrue()
        ->and($manager->isManagerOf($inSupport))->toBeTrue()
        ->and($manager->isManagerOf($inFinance))->toBeFalse()
        ->and($manager->isManagerOf($manager))->toBeFalse();
});

it('gives a sub-department manager no rights over the parent department', function () {
    $it = Department::factory()->create();
    $support = Department::factory()->childOf($it)->create();

    $supportManager = Employee::factory()->inDepartment($support)->create();
    $support->update(['manager_employee_id' => $supportManager->id]);

    $inIt = Employee::factory()->inDepartment($it)->create();

    expect($supportManager->isManagerOf($inIt))->toBeFalse();
});
