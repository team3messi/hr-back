<?php

declare(strict_types=1);

use Laravel\Sanctum\Sanctum;
use Modules\Store\Models\StoreCategory;

require_once __DIR__.'/StoreHelpers.php';

beforeEach(function () {
    $this->s = stSetup();
});

it('lists categories to every logged-in user, by Arabic name, with an is_active filter', function () {
    StoreCategory::factory()->create(['name_ar' => 'ب قرطاسية', 'is_active' => true]);
    StoreCategory::factory()->create(['name_ar' => 'أ أثاث', 'is_active' => true]);
    StoreCategory::factory()->create(['name_ar' => 'ج قديم', 'is_active' => false]);

    foreach (['user', 'managerUser', 'keeper', 'admin', 'hr'] as $who) {
        Sanctum::actingAs($this->s[$who]);
        $this->getJson('/api/v1/store/categories')->assertOk()->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.name_ar', 'أ أثاث')
            ->assertJsonStructure(['data' => [['id', 'name', 'name_ar', 'name_en', 'is_active']], 'meta' => ['total']]);
    }

    $this->getJson('/api/v1/store/categories?is_active=1')->assertOk()->assertJsonCount(2, 'data');
    $this->getJson('/api/v1/store/categories?is_active=0')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name_ar', 'ج قديم');
    $this->getJson('/api/v1/store/categories?is_active=maybe')->assertUnprocessable()->assertJsonValidationErrors('is_active');
});

it('lets store.manage_catalog rename and deactivate a category', function () {
    $category = StoreCategory::factory()->create(['name_ar' => 'قرطاسية']);

    foreach (['keeper', 'admin'] as $who) {
        Sanctum::actingAs($this->s[$who]);
        $this->patchJson("/api/v1/store/categories/{$category->id}", ['name_en' => "Stationery {$who}"])->assertOk()
            ->assertJsonPath('data.name_en', "Stationery {$who}")->assertJsonPath('data.name_ar', 'قرطاسية');
    }

    $this->patchJson("/api/v1/store/categories/{$category->id}", ['is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);
    expect($category->refresh()->is_active)->toBeFalse();
});

it('refuses the update to everyone else, before validation', function () {
    $category = StoreCategory::factory()->create(['name_ar' => 'قرطاسية']);

    foreach (['user', 'managerUser', 'hr'] as $who) {
        Sanctum::actingAs($this->s[$who]);
        $this->patchJson("/api/v1/store/categories/{$category->id}", ['name_ar' => ''])->assertForbidden();
    }

    expect($category->refresh()->name_ar)->toBe('قرطاسية');
});

it('validates the update: unique Arabic name, types; unknown category → 404', function () {
    $category = StoreCategory::factory()->create(['name_ar' => 'قرطاسية']);
    StoreCategory::factory()->create(['name_ar' => 'أثاث']);
    Sanctum::actingAs($this->s['keeper']);

    $this->patchJson("/api/v1/store/categories/{$category->id}", ['name_ar' => 'أثاث'])->assertUnprocessable()->assertJsonValidationErrors('name_ar');
    $this->patchJson("/api/v1/store/categories/{$category->id}", ['name_ar' => 'قرطاسية'])->assertOk(); // its own name is fine
    $this->patchJson("/api/v1/store/categories/{$category->id}", ['is_active' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('is_active');
    $this->patchJson('/api/v1/store/categories/019a0000-0000-7000-8000-000000000000', ['name_ar' => 'y'])->assertNotFound();
});
