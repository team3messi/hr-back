<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Modules\Documents\Models\DocumentType;
use Modules\Identity\Enums\Role;
use Modules\Leave\Models\LeaveType;
use Modules\Organization\Models\Department;

require_once __DIR__.'/../Calendar/helpers.php';

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
});

describe('GET document-types', function () {
    it('is readable by every logged-in role', function (Role $role) {
        $seeded = DocumentType::query()->count(); // system types seeded by migrations (e.g. clearance_certificate)
        DocumentType::factory()->count(3)->create();
        actingAsUser(userWithRoleList($role));

        $this->getJson('/api/v1/document-types?per_page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', $seeded + 3)
            ->assertJsonStructure(['data' => [['id', 'name', 'name_ar', 'name_en', 'visible_to_manager', 'is_financial', 'has_expiry', 'is_active']]]);
    })->with([...plainRoles(), 'hr' => [Role::Hr]]);

    it('filters by is_active', function () {
        $inactive = DocumentType::factory()->create(['is_active' => false]);
        $active = DocumentType::factory()->create();
        actingAsUser(userWithRoleList());

        $rows = collect($this->getJson('/api/v1/document-types?is_active=1&per_page=100')->assertOk()->json('data'));
        expect($rows->pluck('id')->all())->toContain($active->id)->not->toContain($inactive->id)
            ->and($rows->pluck('is_active')->unique()->values()->all())->toBe([true]);
    });

    it('returns the name in the request language', function () {
        $type = DocumentType::factory()->create(['name_ar' => 'شهادة', 'name_en' => 'Certificate']);
        actingAsUser(userWithRoleList());
        $name = fn (string $lang): mixed => collect($this->getJson('/api/v1/document-types?per_page=100', ['Accept-Language' => $lang])->json('data'))
            ->firstWhere('id', $type->id)['name'] ?? null;

        expect($name('en'))->toBe('Certificate')->and($name('ar'))->toBe('شهادة');
    });

    it('requires authentication', function () {
        $this->getJson('/api/v1/document-types')->assertUnauthorized();
    });
});

describe('POST document-types', function () {
    it('creates a type with defaults', function () {
        actingAsUser(userWithRoleList(Role::Hr));

        $this->postJson('/api/v1/document-types', ['name_ar' => 'جواز سفر', 'name_en' => 'Passport', 'has_expiry' => true])
            ->assertCreated()
            ->assertJsonPath('data.name_ar', 'جواز سفر')
            ->assertJsonPath('data.has_expiry', true)
            ->assertJsonPath('data.visible_to_manager', false)
            ->assertJsonPath('data.is_financial', false)
            ->assertJsonPath('data.is_active', true);
    });

    it('validates the payload', function (array $payload, string $error) {
        DocumentType::factory()->create(['name_ar' => 'مكرر']);
        actingAsUser(userWithRoleList(Role::Hr));

        $this->postJson('/api/v1/document-types', ['name_ar' => 'جديد', ...$payload])->assertUnprocessable()->assertJsonValidationErrors($error);
    })->with([
        'missing name' => [['name_ar' => null], 'name_ar'],
        'duplicate name' => [['name_ar' => 'مكرر'], 'name_ar'],
        'non-boolean flag' => [['is_financial' => 'maybe'], 'is_financial'],
    ]);

    it('is forbidden without document_types.manage', function (Role $role) {
        actingAsUser(userWithRoleList($role));

        $this->postJson('/api/v1/document-types', ['name_ar' => 'جديد'])->assertForbidden();
    })->with([...plainRoles()]);

    it('is forbidden for a department manager', function () {
        actingAsUser(managerUserOf(Department::factory()->create()));

        $this->postJson('/api/v1/document-types', ['name_ar' => 'جديد'])->assertForbidden();
    });

    it('requires authentication', function () {
        $this->postJson('/api/v1/document-types', ['name_ar' => 'جديد'])->assertUnauthorized();
    });
});

describe('PATCH document-types/{id}', function () {
    it('updates flags and deactivates a type', function () {
        $type = DocumentType::factory()->create();
        actingAsUser(userWithRoleList(Role::Hr));

        $this->patchJson("/api/v1/document-types/{$type->id}", ['is_active' => false, 'visible_to_manager' => true, 'name_ar' => $type->name_ar])
            ->assertOk()
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.visible_to_manager', true);
    });

    it('rejects a name used by another type', function () {
        DocumentType::factory()->create(['name_ar' => 'مكرر']);
        $type = DocumentType::factory()->create();
        actingAsUser(userWithRoleList(Role::Hr));

        $this->patchJson("/api/v1/document-types/{$type->id}", ['name_ar' => 'مكرر'])->assertUnprocessable()->assertJsonValidationErrors('name_ar');
    });

    it('is forbidden without document_types.manage', function (Role $role) {
        actingAsUser(userWithRoleList($role));

        $this->patchJson('/api/v1/document-types/'.DocumentType::factory()->create()->id, ['is_active' => false])->assertForbidden();
    })->with([...plainRoles()]);

    it('has no delete endpoint', function () {
        actingAsUser(userWithRoleList(Role::Hr));

        $this->deleteJson('/api/v1/document-types/'.DocumentType::factory()->create()->id)->assertStatus(405);
    });
});

describe('system document types', function () {
    it('keeps the manager-visibility and financial flags of a coded type; names stay editable', function () {
        $warning = DocumentType::factory()->create(['visible_to_manager' => false, 'is_financial' => false]);
        $warning->forceFill(['code' => 'warning'])->save();
        actingAsUser(userWithRoleList(Role::Hr));

        $this->patchJson("/api/v1/document-types/{$warning->id}", ['visible_to_manager' => true])
            ->assertUnprocessable()->assertJsonPath('errors.visible_to_manager.0', __('documents.system_type_flags_locked'));
        $this->patchJson("/api/v1/document-types/{$warning->id}", ['is_financial' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('is_financial');
        $this->patchJson("/api/v1/document-types/{$warning->id}", ['name_en' => 'Warning letter', 'visible_to_manager' => false])
            ->assertOk()->assertJsonPath('data.name_en', 'Warning letter');

        expect($warning->fresh()->visible_to_manager)->toBeFalse();

        // An HR-created type (no code) can still be changed.
        $own = DocumentType::factory()->create(['visible_to_manager' => false]);
        $this->patchJson("/api/v1/document-types/{$own->id}", ['visible_to_manager' => true])->assertOk();
    });
});

describe('medical document type (V21)', function () {
    it('locks the flags of a type that a RESTRICTED leave type files its attachments under; unrestricted ones stay editable', function () {
        $medical = DocumentType::factory()->create(['visible_to_manager' => false, 'is_financial' => false]);
        $other = DocumentType::factory()->create(['visible_to_manager' => false]);
        LeaveType::factory()->create(['attachment_document_type_id' => $medical->id, 'attachment_restricted' => true]);
        LeaveType::factory()->create(['attachment_document_type_id' => $other->id, 'attachment_restricted' => false]);
        actingAsUser(userWithRoleList(Role::Hr));

        $this->patchJson("/api/v1/document-types/{$medical->id}", ['visible_to_manager' => true])
            ->assertUnprocessable()->assertJsonPath('errors.visible_to_manager.0', __('documents.system_type_flags_locked'));
        expect($medical->fresh()->visible_to_manager)->toBeFalse();

        $this->patchJson("/api/v1/document-types/{$other->id}", ['visible_to_manager' => true])->assertOk();
    });
});
