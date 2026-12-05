<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Production-safe, idempotent system content for Phases 6–7. Rows are only INSERTED when missing (looked up by a
 * stable code / kind), so later edits by HR or Administration are never overwritten.
 *
 * - The 5 monthly evaluation criteria (docs/REQUIREMENTS.md §10).
 * - System document types for archived letters (code: thank_you_letter, warning, contract_letter, clearance_certificate, training_certificate).
 * - One default letter template per kind (HR edits them; placeholders use {{name}}).
 */
class HrContentSeeder extends Seeder
{
    public function run(): void
    {
        $now = now();

        $criteria = [
            ['attendance_commitment', 'الالتزام بالدوام', 'Attendance commitment'],
            ['work_quality', 'جودة العمل', 'Quality of work'],
            ['task_completion', 'إنجاز المهام', 'Task completion'],
            ['cooperation_communication', 'التعاون والتواصل', 'Cooperation and communication'],
            ['responsibility_initiative', 'المسؤولية والمبادرة', 'Responsibility and initiative'],
        ];

        foreach ($criteria as $position => [$code, $ar, $en]) {
            DB::table('evaluation_criteria')->insertOrIgnore([
                'id' => (string) Str::uuid7(), 'code' => $code, 'name_ar' => $ar, 'name_en' => $en,
                'position' => $position + 1, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        $documentTypes = [
            ['thank_you_letter', 'كتاب شكر', 'Thank-you letter', false],
            ['warning', 'إنذار', 'Warning', false],
            ['contract_letter', 'كتاب عقد', 'Contract letter', false],
            // V50: the files of employment contracts (visible by CONTRACT access, never to managers).
            ['employment_contract', 'عقد العمل', 'Employment contract', false],
            // The clearance certificate (براءة ذمة), archived in the employee's file.
            ['clearance_certificate', 'براءة ذمة', 'Clearance certificate', false],
            // Approved training certificates (the head sees its staff's trainings, T5).
            ['training_certificate', 'شهادة تدريب', 'Training certificate', true],
        ];

        foreach ($documentTypes as [$code, $ar, $en, $visibleToManager]) {
            if (DB::table('document_types')->where('code', $code)->exists()) {
                // G-31: on every run a system letter type keeps the system flags (never visible to managers, never
                // financial), even when an earlier run adopted an HR row with other flags.
                DB::table('document_types')->where('code', $code)
                    ->where(fn ($q) => $q->where('visible_to_manager', '!=', $visibleToManager)->orWhere('is_financial', true))
                    ->update(['visible_to_manager' => $visibleToManager, 'is_financial' => false, 'updated_at' => $now]);

                continue;
            }

            // An HR-created type with the same Arabic name is adopted (gets the code), never duplicated.
            $existing = DB::table('document_types')->where('name_ar', $ar)->whereNull('code')->value('id');

            if (is_string($existing)) {
                // G-31: an adopted HR type takes the system flags too (a system letter type is never visible to managers / financial).
                DB::table('document_types')->where('id', $existing)->update(['code' => $code, 'visible_to_manager' => $visibleToManager, 'is_financial' => false, 'updated_at' => $now]);

                continue;
            }

            DB::table('document_types')->insert([
                'id' => (string) Str::uuid7(), 'code' => $code, 'name_ar' => $ar, 'name_en' => $en,
                'visible_to_manager' => $visibleToManager, 'is_financial' => false, 'has_expiry' => false,
                'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        $common = "الموظف: {{employee_name}} ({{employee_number}})\nالقسم: {{department}}\nالعنوان الوظيفي: {{job_title}}\nالرقم: {{number}}\nالتاريخ: {{date}}\n\n";

        $templates = [
            'thank_you' => ['كتاب شكر وتقدير', 'Thank-you letter',
                $common."تتقدم إدارة الشركة بالشكر والتقدير إلى الموظف المذكور أعلاه {{reason}}.\n\nمع تمنياتنا بدوام التوفيق."],
            'warning_note' => ['لفت نظر', 'Note',
                $common."بتاريخ {{incident_date}}: {{incident_description}}\n\nيوجَّه إليكم لفت نظر. {{decision_note}}"],
            'warning' => ['إنذار', 'Warning',
                $common."بتاريخ {{incident_date}}: {{incident_description}}\n\nيوجَّه إليكم إنذار. {{decision_note}}"],
            'final_warning' => ['إنذار نهائي', 'Final warning',
                $common."بتاريخ {{incident_date}}: {{incident_description}}\n\nيوجَّه إليكم إنذار نهائي. {{decision_note}}"],
            'contract_renewal' => ['كتاب تجديد عقد', 'Contract renewal letter',
                $common."ينتهي عقدكم بتاريخ {{contract_end_date}}، وقد تقرر تجديده حتى {{new_end_date}}.\n{{note}}"],
            'contract_non_renewal' => ['كتاب عدم تجديد عقد', 'Contract non-renewal letter',
                $common."ينتهي عقدكم بتاريخ {{contract_end_date}}، وقد تقرر عدم تجديده.\n{{note}}"],
        ];

        foreach ($templates as $kind => [$ar, $en, $body]) {
            if (DB::table('letter_templates')->where('kind', $kind)->exists()) {
                continue;
            }

            DB::table('letter_templates')->insert([
                'id' => (string) Str::uuid7(), 'kind' => $kind, 'name_ar' => $ar, 'name_en' => $en,
                'body_ar' => $body, 'body_en' => null, 'is_active' => true,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }
}
