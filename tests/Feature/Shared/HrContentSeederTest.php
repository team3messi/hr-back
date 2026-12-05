<?php

declare(strict_types=1);

use Database\Seeders\HrContentSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('seeds criteria, system document types and letter templates once, never overwriting edits', function () {
    $this->seed(HrContentSeeder::class);

    DB::table('evaluation_criteria')->where('code', 'work_quality')->update(['name_ar' => 'جودة الأداء']);
    DB::table('letter_templates')->where('kind', 'warning')->update(['body_ar' => 'نص معدل']);

    $this->seed(HrContentSeeder::class);

    expect(DB::table('evaluation_criteria')->count())->toBe(5)
        ->and(DB::table('evaluation_criteria')->where('code', 'work_quality')->value('name_ar'))->toBe('جودة الأداء')
        ->and(DB::table('letter_templates')->count())->toBe(6)
        ->and(DB::table('letter_templates')->where('kind', 'warning')->value('body_ar'))->toBe('نص معدل')
        ->and(DB::table('document_types')->whereNotNull('code')->pluck('visible_to_manager', 'code')->all())
        ->toEqual(['thank_you_letter' => false, 'warning' => false, 'contract_letter' => false, 'clearance_certificate' => false, 'training_certificate' => true, 'employment_contract' => false]); // V50: contract files follow contract access, never managers
});

it('adopts an existing HR document type with the same Arabic name instead of duplicating it', function () {
    DB::table('document_types')->insert(['id' => (string) Str::uuid7(), 'name_ar' => 'إنذار', 'name_en' => 'Warning (HR)',
        'visible_to_manager' => false, 'is_financial' => false, 'has_expiry' => false, 'is_active' => true,
        'created_at' => now(), 'updated_at' => now()]);

    $this->seed(HrContentSeeder::class);

    expect(DB::table('document_types')->where('name_ar', 'إنذار')->count())->toBe(1)
        ->and(DB::table('document_types')->where('name_ar', 'إنذار')->value('code'))->toBe('warning');
});
