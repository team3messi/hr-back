<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Modules\Documents\Models\DocumentType;
use Modules\Identity\Enums\Role;
use Modules\Organization\Models\Department;

require_once __DIR__.'/../Calendar/w3_helpers.php';

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
});

describe('GET document-types', function () {
    it('is readable by every logged-in role', function (Role $role) {
        DocumentType::factory()->count(3)->create();
        w3ActingAs(w3User($role));

        $this->getJson('/api/v1/document-types?per_page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 3)
            ->assertJsonStructure(['data' => [['id', 'name', 'name_ar', 'name_en', 'visible_to_manager', 'is_financial', 'has_expiry', 'is_active']]]);
    })->with([...w3PlainRoles(), 'hr' => [Role::Hr], 'administration' => [Role::Administration]]);

    it('filters by is_active', function () {
        DocumentType::factory()->create(['is_active' => false]);
        DocumentType::factory()->create();
        w3ActingAs(w3User());

        $this->getJson('/api/v1/document-types?is_active=1')->assertJsonCount(1, 'data')->assertJsonPath('data.0.is_active', true);
    });

    it('returns the name in the request language', function () {
        DocumentType::factory()->create(['name_ar' => 'شهادة', 'name_en' => 'Certificate']);
        w3ActingAs(w3User());

        $this->getJson('/api/v1/document-types', ['Accept-Language' => 'en'])->assertJsonPath('data.0.name', 'Certificate');
        $this->getJson('/api/v1/document-types', ['Accept-Language' => 'ar'])->assertJsonPath('data.0.name', 'شهادة');
    });

    it('requires authentication', function () {
        $this->getJson('/api/v1/document-types')->assertUnauthorized();
    });
});

describe('POST document-types', function () {
    it('creates a type with defaults', function () {
        w3ActingAs(w3User(Role::Hr));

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
        w3ActingAs(w3User(Role::Hr));

        $this->postJson('/api/v1/document-types', ['name_ar' => 'جديد', ...$payload])->assertUnprocessable()->assertJsonValidationErrors($error);
    })->with([
        'missing name' => [['name_ar' => null], 'name_ar'],
        'duplicate name' => [['name_ar' => 'مكرر'], 'name_ar'],
        'non-boolean flag' => [['is_financial' => 'maybe'], 'is_financial'],
    ]);

    it('is forbidden without document_types.manage', function (Role $role) {
        w3ActingAs(w3User($role));

        $this->postJson('/api/v1/document-types', ['name_ar' => 'جديد'])->assertForbidden();
    })->with([...w3PlainRoles(), 'administration' => [Role::Administration]]);

    it('is forbidden for a department manager', function () {
        w3ActingAs(w3ManagerOf(Department::factory()->create()));

        $this->postJson('/api/v1/document-types', ['name_ar' => 'جديد'])->assertForbidden();
    });

    it('requires authentication', function () {
        $this->postJson('/api/v1/document-types', ['name_ar' => 'جديد'])->assertUnauthorized();
    });
});

describe('PATCH document-types/{id}', function () {
    it('updates flags and deactivates a type', function () {
        $type = DocumentType::factory()->create();
        w3ActingAs(w3User(Role::Hr));

        $this->patchJson("/api/v1/document-types/{$type->id}", ['is_active' => false, 'visible_to_manager' => true, 'name_ar' => $type->name_ar])
            ->assertOk()
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.visible_to_manager', true);
    });

    it('rejects a name used by another type', function () {
        DocumentType::factory()->create(['name_ar' => 'مكرر']);
        $type = DocumentType::factory()->create();
        w3ActingAs(w3User(Role::Hr));

        $this->patchJson("/api/v1/document-types/{$type->id}", ['name_ar' => 'مكرر'])->assertUnprocessable()->assertJsonValidationErrors('name_ar');
    });

    it('is forbidden without document_types.manage', function (Role $role) {
        w3ActingAs(w3User($role));

        $this->patchJson('/api/v1/document-types/'.DocumentType::factory()->create()->id, ['is_active' => false])->assertForbidden();
    })->with([...w3PlainRoles(), 'administration' => [Role::Administration]]);

    it('has no delete endpoint', function () {
        w3ActingAs(w3User(Role::Hr));

        $this->deleteJson('/api/v1/document-types/'.DocumentType::factory()->create()->id)->assertStatus(405);
    });
});
