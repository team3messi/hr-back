<?php

declare(strict_types=1);

/*
 * BYPASS PROBE (re-verification of G-31). Target: tests/Security/Letters/.
 * Fix under review: database/seeders/HrContentSeeder.php:53-54 sets visible_to_manager/is_financial on ADOPTION only.
 * Bypass: a database seeded BEFORE the fix already holds the adopted type with a code and visible_to_manager = true.
 * Re-seeding skips it (HrContentSeeder.php:46-48: `where('code', $code)->exists` → continue), no 2026_11_22 migration
 * repairs it (only 2026_11_21_110100 fixes thank_you_letter), and SaveDocumentType.php:26-31 now LOCKS the flags of a
 * coded type, so HR cannot even turn it off via PATCH: archived warnings / contract letters stay visible to managers.
 * SAFE behaviour: after seeding (or migrating), every system letter type (warning, contract_letter, thank_you_letter)
 * has visible_to_manager = false and is_financial = false, whatever state it was in.
 * NOTE: if the developer chooses a data migration instead, replace the seed call by running that migration's up.
 */

use Database\Seeders\HrContentSeeder;
use Illuminate\Support\Facades\DB;
use Modules\Documents\Models\DocumentType;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
});

it('G-31 bypass: a type adopted before the fix (code set, visible) is hidden again', function () {
    // The pre-fix adoption result: an HR type that got the code but kept its manager visibility.
    DocumentType::factory()->visibleToManager()->create(['name_ar' => 'إنذار', 'name_en' => 'Warning (HR made)', 'code' => 'warning']);
    DocumentType::factory()->visibleToManager()->create(['name_ar' => 'كتاب عقد', 'name_en' => 'Contract letter (HR made)', 'code' => 'contract_letter']);

    $this->seed(HrContentSeeder::class);
    // The project repaired existing databases with a data migration (2026_11_22_160100): run it like a deploy would.
    (require database_path('migrations/2026_11_22_160100_reassert_system_document_type_flags.php'))->up();

    $visible = DB::table('document_types')->whereIn('code', ['warning', 'contract_letter', 'thank_you_letter'])
        ->where(fn ($q) => $q->where('visible_to_manager', true)->orWhere('is_financial', true))->pluck('code')->all();
    expect($visible)->toBe([], 'G-31 bypass: system letter types still visible to managers: '.implode(',', $visible));
});
