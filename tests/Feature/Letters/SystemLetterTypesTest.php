<?php

declare(strict_types=1);

use Database\Seeders\HrContentSeeder;
use Illuminate\Support\Facades\DB;

/* G-31: every seeder run re-asserts the flags of the coded system letter types. */

it('hides coded letter types from managers again on every seeder run', function () {
    $this->seed(HrContentSeeder::class);
    DB::table('document_types')->whereNotNull('code')->whereIn('code', ['warning', 'thank_you_letter', 'contract_letter'])
        ->update(['visible_to_manager' => true, 'is_financial' => true]);

    $this->seed(HrContentSeeder::class);

    expect(DB::table('document_types')->whereIn('code', ['warning', 'thank_you_letter', 'contract_letter'])
        ->where(fn ($q) => $q->where('visible_to_manager', true)->orWhere('is_financial', true))->count())->toBe(0);
});
