<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * V51: the upload form lists the document types HR may file by hand; the system types (with a code) are never
     * offered there, so a fresh system had an empty list. These common employee documents are added once (never
     * touching a type that already has the name); HR edits, adds or deactivates them under "document types".
     */
    private const array TYPES = [
        ['الهوية الوطنية', 'National ID', true],
        ['شهادة الجنسية', 'Certificate of nationality', false],
        ['جواز السفر', 'Passport', true],
        ['بطاقة السكن', 'Residence card', false],
        ['الشهادة الدراسية', 'Academic certificate', false],
        ['شهادة خبرة', 'Experience certificate', false],
        ['السيرة الذاتية', 'CV', false],
        ['كتاب التعيين', 'Appointment letter', false],
        ['صورة شخصية', 'Personal photo', false],
        ['شهادة صحية', 'Health certificate', true],
        ['وثيقة أخرى', 'Other document', false],
    ];

    public function up(): void
    {
        foreach (self::TYPES as [$ar, $en, $expiry]) {
            DB::table('document_types')->insertOrIgnore([
                'id' => (string) Str::uuid7(),
                'name_ar' => $ar,
                'name_en' => $en,
                'visible_to_manager' => false,
                'is_financial' => false,
                'has_expiry' => $expiry,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Only the untouched, unused ones: a type that holds documents (or was renamed) stays.
        DB::table('document_types')->whereIn('name_ar', array_column(self::TYPES, 0))->whereNull('code')
            ->whereNotIn('id', DB::table('employee_documents')->select('document_type_id'))->delete();
    }
};
