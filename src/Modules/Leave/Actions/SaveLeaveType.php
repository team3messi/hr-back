<?php

declare(strict_types=1);

namespace Modules\Leave\Actions;

use Illuminate\Validation\ValidationException;
use Modules\Documents\Models\DocumentType;
use Modules\Leave\Enums\BalanceMode;
use Modules\Leave\Enums\LeaveCounting;
use Modules\Leave\Enums\LeaveUnit;
use Modules\Leave\Models\LeaveType;

/**
 * Creates or updates a leave type. HR-created types have no code. On system types the unit and the
 * balance mode never change. The resulting combination must be consistent:
 *  - minutes (hourly): balance monthly_quota or none, working-day counting, step and min/max minutes
 *    set (min and max multiples of the step, min <= max), no day-only rules;
 *  - days: balance accrual_monthly, annual_grant or none, no minute rules; half days only with
 *    working-day counting; not both max_per_request and fixed_per_request;
 *  - carry_over_max only for accrual_monthly;
 *  - restricted attachments (medical, E5/D6) are never copied into a document type visible to
 *    department managers (D5).
 */
final class SaveLeaveType
{
    private const array LOCKED_ON_SYSTEM = ['unit', 'balance_mode'];

    /** @param  array<string, mixed>  $attributes */
    public function handle(?LeaveType $type, array $attributes): LeaveType
    {
        if ($type instanceof LeaveType && $type->is_system) {
            $this->assertSystemFieldsUnchanged($type, $attributes);
        }

        $type ??= new LeaveType([
            'allows_half_day' => false,
            'attachment_restricted' => false,
            'same_day_only' => false,
            'start_after_today' => false,
            'is_active' => true,
            'is_system' => false,
        ]);

        $type->fill($attributes);
        $this->assertConsistent($type);
        $type->save();

        return $type;
    }

    /** @param  array<string, mixed>  $attributes */
    private function assertSystemFieldsUnchanged(LeaveType $type, array $attributes): void
    {
        $errors = [];

        foreach (self::LOCKED_ON_SYSTEM as $field) {
            $current = $type->getAttribute($field);
            $currentValue = $current instanceof \BackedEnum ? $current->value : $current;

            if (array_key_exists($field, $attributes) && $attributes[$field] !== $currentValue) {
                $errors[$field] = __('leave.system_type_locked');
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function assertConsistent(LeaveType $type): void
    {
        $errors = [];
        $minutes = $type->unit === LeaveUnit::Minutes;

        if ($minutes) {
            if (! in_array($type->balance_mode, [BalanceMode::MonthlyQuota, BalanceMode::None], true)) {
                $errors['balance_mode'] = __('leave.rule_balance_mode_minutes');
            }

            if ($type->counting !== LeaveCounting::WorkingDays) {
                $errors['counting'] = __('leave.rule_counting_minutes');
            }

            foreach (['step_minutes', 'min_per_request_minutes', 'max_per_request_minutes'] as $field) {
                if ($type->getAttribute($field) === null) {
                    $errors[$field] = __('leave.rule_required_for_minutes');
                }
            }

            $step = $type->step_minutes;
            $min = $type->min_per_request_minutes;
            $max = $type->max_per_request_minutes;

            if ($step !== null && $min !== null && $max !== null) {
                if ($min % $step !== 0 || $max % $step !== 0) {
                    $errors['step_minutes'] = __('leave.rule_minutes_step');
                }

                if ($min > $max) {
                    $errors['min_per_request_minutes'] = __('leave.rule_min_over_max');
                }
            }

            foreach (['allows_half_day' => false, 'carry_over_max' => null, 'max_per_request' => null, 'fixed_per_request' => null] as $field => $allowed) {
                if ($type->getAttribute($field) !== $allowed) {
                    $errors[$field] = __('leave.rule_days_only');
                }
            }
        } else {
            if ($type->balance_mode === BalanceMode::MonthlyQuota) {
                $errors['balance_mode'] = __('leave.rule_quota_minutes_only');
            }

            foreach (['step_minutes', 'min_per_request_minutes', 'max_per_request_minutes'] as $field) {
                if ($type->getAttribute($field) !== null) {
                    $errors[$field] = __('leave.rule_minutes_only');
                }
            }

            if ($type->allows_half_day && $type->counting !== LeaveCounting::WorkingDays) {
                $errors['allows_half_day'] = __('leave.rule_half_day_working_days');
            }

            if ($type->max_per_request !== null && $type->fixed_per_request !== null) {
                $errors['fixed_per_request'] = __('leave.rule_fixed_and_max');
            }
        }

        if ($type->attachment_restricted && $type->attachment_document_type_id !== null) {
            $visible = DocumentType::query()->whereKey($type->attachment_document_type_id)->value('visible_to_manager');

            if ($visible === true) {
                $errors['attachment_document_type_id'] = __('leave.rule_restricted_document_type');
            }
        }

        if ($type->carry_over_max !== null && $type->balance_mode !== BalanceMode::AccrualMonthly) {
            $errors['carry_over_max'] = __('leave.rule_carry_over_accrual_only');
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
