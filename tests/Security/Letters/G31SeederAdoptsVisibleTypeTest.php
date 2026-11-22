<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC (Phase 10, Low). Target: tests/Security/Letters/. G-31 (Low): HrContentSeeder adopts an
 * HR-created document type whose Arabic name equals a system type ("إنذار", "كتاب شكر", "كتاب عقد") by giving it the
 * system code, and keeps the old row's flags. If HR had created it with visible_to_manager = true, every archived
 * warning / thank-you / contract letter becomes visible to managers, and the type is now a locked system type (its flags
 * can no longer be fixed through the API).
 * SAFE behaviour: after the seeder runs, every system letter type (code thank_you_letter, warning, contract_letter) has
 * visible_to_manager = false and is_financial = false, whether it was inserted or adopted. (Adopting and resetting the
 * flags, or not adopting and creating a fresh system row, both satisfy this.)
 * Tagged test FAILS today: the adopted "إنذار" row keeps visible_to_manager = true.
 */

use Database\Seeders\HrContentSeeder;
use Illuminate\Support\Facades\DB;
use Modules\Documents\Models\DocumentType;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
});

it('G-31: an adopted HR type never makes archived warnings visible to managers', function () {
    DocumentType::factory()->visibleToManager()->create(['name_ar' => 'إنذار', 'name_en' => 'Warning (HR made)']);

    $this->seed(HrContentSeeder::class);

    $warning = DB::table('document_types')->where('code', 'warning')->sole();
    expect((bool) $warning->visible_to_manager)->toBeFalse('G-31: the system warning type is visible to managers')
        ->and((bool) $warning->is_financial)->toBeFalse();
});

it('G-31 guard: on a clean database the system letter types are hidden from managers', function () {
    $this->seed(HrContentSeeder::class);

    $types = DB::table('document_types')->whereIn('code', ['thank_you_letter', 'warning', 'contract_letter'])->get();
    expect($types)->toHaveCount(3)
        ->and($types->every(fn ($t): bool => ! (bool) $t->visible_to_manager))->toBeTrue();
});
