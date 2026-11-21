<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC (Phase 1). P-B01 (Low-Med). Scenario: hrStaff works in HRD, whose department head ($hr) also
 * holds the hr role. hrStaff files a complaint against an OPS colleague and chooses "confidential" precisely to keep
 * it from their own head. $hr is in the HR pool → GET /complaints/{id} → 200 with content.
 * Safe (rule: confidential is never seen by the complainant's department head): $hr gets 404 / ViewerRole::None.
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Complaints\Enums\ComplaintLevel;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

it('P-B01: a confidential complaint is hidden from the complainant\'s own department head even when that head holds hr', function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $w = CoreWorld::build();
    $c = CoreWorld::file($w->hrStaff, [$w->opsWorker], ComplaintLevel::Confidential);

    Sanctum::actingAs($w->hr);
    $this->getJson("/api/v1/complaints/{$c->id}")->assertNotFound();
})->group('security-spec');
