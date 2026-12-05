<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * V52: the employment types (= contract types) become a list HR edits in the settings. The code is what employees,
 * contracts, job history and leave entitlements store; the four former fixed types start the list unchanged.
 */
return new class extends Migration
{
    private const array BUILT_IN = [
        ['permanent', 'دائم', 'Permanent', false],
        ['fixed_term', 'عقد محدد المدة', 'Fixed-term contract', true],
        ['part_time', 'دوام جزئي', 'Part-time', false],
        ['trainee', 'متدرب', 'Trainee', true],
    ];

    public function up(): void
    {
        Schema::create('employment_types', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('code', 32)->unique();
            $table->string('name_ar', 100)->unique();
            $table->string('name_en', 100)->nullable();
            $table->boolean('requires_end_date')->default(false);
            $table->boolean('is_active')->default(true)->index();
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
        });

        foreach (self::BUILT_IN as $position => [$code, $ar, $en, $requiresEnd]) {
            DB::table('employment_types')->insert([
                'id' => (string) Str::uuid7(), 'code' => $code, 'name_ar' => $ar, 'name_en' => $en,
                'requires_end_date' => $requiresEnd, 'is_active' => true, 'position' => $position + 1,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('employment_types');
    }
};
