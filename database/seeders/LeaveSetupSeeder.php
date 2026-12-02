<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Leave and approval defaults (owner decisions R1–R12, D7, D8, E5, E11). Idempotent: existing rows (by code / type)
 * are left untouched, so HR's later edits are never overwritten. HR can change everything afterwards.
 */
class LeaveSetupSeeder extends Seeder
{
    public function run(): void
    {
        $types = [
            'annual' => [
                'name_ar' => 'إجازة اعتيادية', 'name_en' => 'Annual leave',
                'unit' => 'days', 'counting' => 'working_days', 'balance_mode' => 'accrual_monthly',
                'carry_over_max' => 366, 'min_notice_working_days' => 1, // V48: all unused days carry over (366 = never caps)
            ],
            'sick' => [
                'name_ar' => 'إجازة مرضية', 'name_en' => 'Sick leave',
                'unit' => 'days', 'counting' => 'working_days', 'balance_mode' => 'annual_grant',
                'attachment_required_over' => 1, 'attachment_restricted' => true, 'late_submission_working_days' => 3,
            ],
            'unpaid' => [
                'name_ar' => 'إجازة بدون راتب', 'name_en' => 'Unpaid leave',
                'unit' => 'days', 'counting' => 'working_days', 'balance_mode' => 'none',
                'max_per_request' => 30, 'start_after_today' => true,
            ],
            'maternity' => [
                'name_ar' => 'إجازة أمومة', 'name_en' => 'Maternity leave',
                'unit' => 'days', 'counting' => 'calendar_days', 'balance_mode' => 'none',
                'fixed_per_request' => 98, 'gender' => 'female', 'attachment_required_over' => 0,
                'attachment_restricted' => true, 'start_after_today' => true,
            ],
            'hourly' => [
                'name_ar' => 'إجازة زمنية', 'name_en' => 'Hourly leave',
                'unit' => 'minutes', 'counting' => 'working_days', 'balance_mode' => 'monthly_quota',
                'min_per_request_minutes' => 30, 'max_per_request_minutes' => 180, 'step_minutes' => 15,
                'same_day_only' => true,
            ],
        ];

        // Per leave type × employment type: [eligible, amount] (D8 amounts in days, minutes for hourly; null = no balance).
        // Interns/trainees (2026-11-19): sick 7, hourly 3 h, unpaid allowed; annual and maternity NOT allowed by default.
        // Reduced schedules are pro-rated at runtime by the employee's schedule, whatever the employment type.
        $rules = [
            'annual' => ['permanent' => [true, 24], 'fixed_term' => [true, 24], 'part_time' => [true, 24], 'trainee' => [false, null]],
            'sick' => ['permanent' => [true, 14], 'fixed_term' => [true, 14], 'part_time' => [true, 14], 'trainee' => [true, 7]],
            'hourly' => ['permanent' => [true, 180], 'fixed_term' => [true, 180], 'part_time' => [true, 180], 'trainee' => [true, 180]],
            'unpaid' => ['permanent' => [true, null], 'fixed_term' => [true, null], 'part_time' => [true, null], 'trainee' => [true, null]],
            'maternity' => ['permanent' => [true, null], 'fixed_term' => [true, null], 'part_time' => [true, null], 'trainee' => [false, null]],
        ];

        $now = now();

        foreach ($types as $code => $attributes) {
            $id = DB::table('leave_types')->where('code', $code)->value('id');

            if ($id === null) {
                $id = (string) Str::uuid7();
                DB::table('leave_types')->insert(array_merge([
                    'id' => $id, 'code' => $code, 'is_system' => true, 'is_active' => true,
                    'created_at' => $now, 'updated_at' => $now,
                ], $attributes));
            }

            foreach ($rules[$code] as $employmentType => [$eligible, $amount]) {
                $exists = DB::table('leave_entitlement_defaults')
                    ->where(['leave_type_id' => $id, 'employment_type' => $employmentType])->exists();

                if (! $exists) {
                    DB::table('leave_entitlement_defaults')->insert([
                        'id' => (string) Str::uuid7(), 'leave_type_id' => $id, 'employment_type' => $employmentType,
                        'is_eligible' => $eligible, 'amount' => $amount, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }
        }

        // Default approval chains (R15, D10, D11). Administration edits them later (D1).
        $chains = [
            'leave' => [
                'name_ar' => 'مسار الإجازات', 'name_en' => 'Leave approval',
                'steps' => [
                    ['department_manager', null, 'بانتظار رئيس القسم', 'Awaiting department manager', 2, 3],
                    ['role', 'hr', 'بانتظار الموارد البشرية', 'Awaiting HR', 2, null],
                ],
            ],
            'fingerprint_correction' => [
                'name_ar' => 'مسار تصحيح البصمة', 'name_en' => 'Fingerprint correction approval',
                'steps' => [
                    ['department_manager', null, 'بانتظار رئيس القسم', 'Awaiting department manager', 2, 3],
                    ['role', 'hr', 'بانتظار الموارد البشرية', 'Awaiting HR', 2, null],
                ],
            ],
            'store_item' => [
                'name_ar' => 'مسار طلبات المخزن', 'name_en' => 'Store item request approval',
                'steps' => [
                    ['department_manager', null, 'بانتظار رئيس القسم', 'Awaiting department manager', 2, 3],
                    ['role', 'hr', 'بانتظار الإدارة والموارد البشرية', 'Awaiting Administration & HR', 2, null],
                ],
            ],
            'memo' => [
                'name_ar' => 'مسار المطالعات', 'name_en' => 'Memo approval',
                'steps' => [
                    ['department_manager', null, 'بانتظار رئيس القسم', 'Awaiting department manager', 2, 3],
                    ['role', 'hr', 'بانتظار الإدارة والموارد البشرية', 'Awaiting Administration & HR', 2, null],
                ],
            ],
            'administrative_need' => [
                'name_ar' => 'مسار طلبات الاحتياج الإداري', 'name_en' => 'Administrative need approval',
                'steps' => [
                    ['department_manager', null, 'بانتظار رئيس القسم', 'Awaiting department manager', 2, 3],
                    ['role', 'hr', 'بانتظار الإدارة والموارد البشرية', 'Awaiting Administration & HR', 2, null],
                ],
            ],
        ];

        foreach ($chains as $requestType => $chain) {
            if (DB::table('approval_chains')->where('request_type', $requestType)->exists()) {
                continue;
            }

            $chainId = (string) Str::uuid7();
            DB::table('approval_chains')->insert([
                'id' => $chainId, 'request_type' => $requestType, 'name_ar' => $chain['name_ar'],
                'name_en' => $chain['name_en'], 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);

            foreach ($chain['steps'] as $i => [$kind, $role, $labelAr, $labelEn, $remind, $escalate]) {
                DB::table('approval_chain_steps')->insert([
                    'id' => (string) Str::uuid7(), 'approval_chain_id' => $chainId, 'position' => $i + 1,
                    'approver_kind' => $kind, 'approver_role' => $role, 'label_ar' => $labelAr, 'label_en' => $labelEn,
                    'reminder_after_working_days' => $remind, 'escalate_after_working_days' => $escalate,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }
}
