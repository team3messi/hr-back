<?php

declare(strict_types=1);

use Laravel\Sanctum\Sanctum;
use Modules\Documents\Models\DocumentType;
use Modules\Identity\Enums\Role;
use Modules\Leave\Models\LeaveType;

require_once __DIR__.'/Support/helpers.php';

beforeEach(function () {
    lvSetup();
});

/** @return array<string, mixed> */
function lvCustomType(array $overrides = []): array
{
    return [
        'name_ar' => 'إجازة زواج', 'name_en' => 'Marriage leave',
        'unit' => 'days', 'counting' => 'working_days', 'balance_mode' => 'none',
        'fixed_per_request' => 5, ...$overrides,
    ];
}

describe('GET leave-types', function () {
    it('is readable by every logged-in role, system types first, with the name in the request language', function (Role $role) {
        Sanctum::actingAs(userWithRoles([$role]));

        $this->getJson('/api/v1/leave-types', ['Accept-Language' => 'en'])
            ->assertOk()
            ->assertJsonCount(5, 'data')
            ->assertJsonPath('data.0.is_system', true)
            ->assertJsonFragment(['code' => 'hourly', 'name' => 'Hourly leave', 'unit' => 'minutes', 'step_minutes' => 1]);
    })->with(Role::cases());

    it('filters by is_active and requires authentication', function () {
        lvType('unpaid')->update(['is_active' => false]);
        Sanctum::actingAs(userWithRoles());

        $this->getJson('/api/v1/leave-types?is_active=0')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.code', 'unpaid');

        $this->app['auth']->forgetGuards();
        $this->withoutToken()->getJson('/api/v1/leave-types')->assertUnauthorized();
    });
});

describe('POST / PATCH leave-types', function () {
    it('lets hr create a type without a code', function () {
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->postJson('/api/v1/leave-types', lvCustomType(['code' => 'hack', 'is_system' => true]))
            ->assertCreated()
            ->assertJsonPath('data.code', null)
            ->assertJsonPath('data.is_system', false)
            ->assertJsonPath('data.fixed_per_request', 5)
            ->assertJsonPath('data.is_active', true);
    });

    it('rejects inconsistent rule combinations', function (array $payload, string $field) {
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->postJson('/api/v1/leave-types', lvCustomType($payload))->assertUnprocessable()->assertJsonValidationErrors($field);
    })->with([
        'minutes without a quota' => [['unit' => 'minutes', 'balance_mode' => 'accrual_monthly', 'fixed_per_request' => null, 'step_minutes' => 15, 'min_per_request_minutes' => 15, 'max_per_request_minutes' => 60], 'balance_mode'],
        'minutes without steps' => [['unit' => 'minutes', 'balance_mode' => 'monthly_quota', 'fixed_per_request' => null], 'step_minutes'],
        'min not on the step' => [['unit' => 'minutes', 'balance_mode' => 'monthly_quota', 'fixed_per_request' => null, 'step_minutes' => 15, 'min_per_request_minutes' => 20, 'max_per_request_minutes' => 60], 'step_minutes'],
        'quota for days' => [['balance_mode' => 'monthly_quota'], 'balance_mode'],
        'half days (removed, owner decision)' => [['allows_half_day' => true], 'allows_half_day'],
        'fixed and max together' => [['max_per_request' => 10], 'fixed_per_request'],
        'carry-over without accrual' => [['carry_over_max' => 5], 'carry_over_max'],
        'duplicate Arabic name' => [['name_ar' => 'إجازة اعتيادية'], 'name_ar'],
        'unknown unit' => [['unit' => 'weeks'], 'unit'],
    ]);

    it('locks the unit and balance mode of system types but lets hr edit their rules', function () {
        Sanctum::actingAs(userWithRoles([Role::Hr]));
        $annual = lvType('annual');

        $this->patchJson("/api/v1/leave-types/{$annual->id}", ['balance_mode' => 'none'])
            ->assertUnprocessable()->assertJsonValidationErrors('balance_mode');
        $this->patchJson("/api/v1/leave-types/{$annual->id}", ['unit' => 'minutes'])
            ->assertUnprocessable()->assertJsonValidationErrors('unit');
        $this->patchJson("/api/v1/leave-types/{$annual->id}", ['carry_over_max' => 15, 'name_en' => 'Annual'])
            ->assertOk()
            ->assertJsonPath('data.carry_over_max', 15)
            ->assertJsonPath('data.code', 'annual');
    });

    it('refuses a manager-visible document type for restricted (medical) attachments (D5, E5)', function () {
        Sanctum::actingAs(userWithRoles([Role::Hr]));
        $visible = DocumentType::factory()->visibleToManager()->create();
        $hidden = DocumentType::factory()->create();
        $sick = lvType('sick');

        $this->patchJson("/api/v1/leave-types/{$sick->id}", ['attachment_document_type_id' => $visible->id])
            ->assertUnprocessable()->assertJsonValidationErrors('attachment_document_type_id');
        $this->patchJson("/api/v1/leave-types/{$sick->id}", ['attachment_document_type_id' => $hidden->id])
            ->assertOk()->assertJsonPath('data.attachment_document_type_id', $hidden->id);
        $this->patchJson('/api/v1/leave-types/'.lvType('annual')->id, ['attachment_document_type_id' => $visible->id])
            ->assertOk(); // annual attachments are not restricted
        $this->patchJson("/api/v1/leave-types/{$sick->id}", ['attachment_restricted' => false, 'attachment_document_type_id' => $visible->id])
            ->assertOk();
    });

    it('is forbidden without leave_types.manage', function (Role $role) {
        Sanctum::actingAs(userWithRoles([$role], withEmployee: ! in_array($role, [Role::SystemAdmin], true)));

        $this->postJson('/api/v1/leave-types', lvCustomType())->assertForbidden();
        $this->patchJson('/api/v1/leave-types/'.lvType('annual')->id, ['name_en' => 'x'])->assertForbidden();
    })->with(rolesExcept([Role::Hr]));
});

describe('leave-types/{id}/entitlements (I2)', function () {
    it('lists eligibility and amounts per employment type for anyone logged in', function () {
        Sanctum::actingAs(userWithRoles());

        $this->getJson('/api/v1/leave-types/'.lvType('annual')->id.'/entitlements')
            ->assertOk()
            ->assertJsonCount(4, 'data')
            ->assertJsonFragment(['employment_type' => 'permanent', 'is_eligible' => true, 'amount' => 21])
            ->assertJsonFragment(['employment_type' => 'trainee', 'is_eligible' => false, 'amount' => null]);
    });

    it('lets hr change only the sent employment types and fields', function () {
        Sanctum::actingAs(userWithRoles([Role::Hr]));
        $annual = lvType('annual');

        $this->putJson("/api/v1/leave-types/{$annual->id}/entitlements", ['entitlements' => [
            'trainee' => ['is_eligible' => true, 'amount' => 6],
            'part_time' => ['amount' => 18.5],
        ]])
            ->assertOk()
            ->assertJsonFragment(['employment_type' => 'trainee', 'is_eligible' => true, 'amount' => 6])
            ->assertJsonFragment(['employment_type' => 'part_time', 'is_eligible' => true, 'amount' => 18.5])
            ->assertJsonFragment(['employment_type' => 'permanent', 'is_eligible' => true, 'amount' => 21]);
    });

    it('creates the rows of a new type (missing = eligible without amount)', function () {
        Sanctum::actingAs(userWithRoles([Role::Hr]));
        $type = LeaveType::query()->create(lvCustomType(['fixed_per_request' => null]));

        $this->getJson("/api/v1/leave-types/{$type->id}/entitlements")->assertJsonFragment(['employment_type' => 'trainee', 'is_eligible' => true, 'amount' => null]);
        $this->putJson("/api/v1/leave-types/{$type->id}/entitlements", ['entitlements' => ['trainee' => ['is_eligible' => false]]])
            ->assertOk()->assertJsonFragment(['employment_type' => 'trainee', 'is_eligible' => false]);
    });

    it('rejects amounts on types without a balance, off-step minutes and unknown keys', function () {
        lvType('hourly')->update(['step_minutes' => 15]); // V51: the seeded type is 1 minute; a type may still have steps
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->putJson('/api/v1/leave-types/'.lvType('unpaid')->id.'/entitlements', ['entitlements' => ['permanent' => ['amount' => 5]]])
            ->assertUnprocessable()->assertJsonValidationErrors('entitlements.permanent.amount');
        $this->putJson('/api/v1/leave-types/'.lvType('hourly')->id.'/entitlements', ['entitlements' => ['permanent' => ['amount' => 100]]])
            ->assertUnprocessable()->assertJsonValidationErrors('entitlements.permanent.amount');
        $this->putJson('/api/v1/leave-types/'.lvType('annual')->id.'/entitlements', ['entitlements' => ['intern' => ['amount' => 5]]])
            ->assertUnprocessable()->assertJsonValidationErrors('entitlements');
    });

    it('is forbidden without leave_types.manage', function () {
        Sanctum::actingAs(userWithRoles([Role::DeputyCeo]));

        $this->putJson('/api/v1/leave-types/'.lvType('annual')->id.'/entitlements', ['entitlements' => ['trainee' => ['is_eligible' => true]]])
            ->assertForbidden();
    });
});
