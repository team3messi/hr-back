<?php

declare(strict_types=1);

namespace Modules\Leave\Http\Requests;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\Documents\Models\DocumentType;
use Modules\Employees\Enums\Gender;
use Modules\Leave\Enums\BalanceMode;
use Modules\Leave\Enums\LeaveCounting;
use Modules\Leave\Enums\LeaveUnit;
use Modules\Leave\Models\LeaveType;

/**
 * Create (POST) or update (PATCH) a leave type. Field combinations are checked on the resulting type
 * (see SaveLeaveType). Types are never deleted: deactivate them.
 */
final class SaveLeaveTypeRequest extends FormRequest
{
    public function authorize(): bool
    {
        $type = $this->route('leaveType');

        return $type instanceof LeaveType
            ? Gate::allows('update', $type)
            : Gate::allows('create', LeaveType::class);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $type = $this->route('leaveType');
        $required = $type instanceof LeaveType ? 'sometimes' : 'required';

        return [
            'name_ar' => [$required, 'string', 'max:255', Rule::unique('leave_types', 'name_ar')->ignore($type instanceof LeaveType ? $type->id : null)],
            'name_en' => ['sometimes', 'nullable', 'string', 'max:255'],
            /** `days` or `minutes` (hourly leave). Locked on system types. */
            'unit' => [$required, Rule::enum(LeaveUnit::class)],
            /** `working_days` (weekends/holidays not counted) or `calendar_days`. Minutes types always use working days. */
            'counting' => [$required, Rule::enum(LeaveCounting::class)],
            /** `accrual_monthly`, `annual_grant`, `monthly_quota` (minutes types) or `none`. Locked on system types. */
            'balance_mode' => [$required, Rule::enum(BalanceMode::class)],
            /** Always false: half days were removed (only full days and hourly leave); true is refused. */
            'allows_half_day' => ['sometimes', 'boolean'],
            /** Days carried into the next year (accrual_monthly only); null = no carry-over. */
            'carry_over_max' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:366'],
            'max_per_request' => ['sometimes', 'nullable', 'numeric', 'min:0.5', 'max:366'],
            /** Every request has exactly this many days (e.g. maternity 98). */
            'fixed_per_request' => ['sometimes', 'nullable', 'numeric', 'min:0.5', 'max:366'],
            'min_per_request_minutes' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1440'],
            'max_per_request_minutes' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1440'],
            'step_minutes' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:240'],
            /** Only employees of this gender may use the type; null = everyone. */
            'gender' => ['sometimes', 'nullable', Rule::enum(Gender::class)],
            /** A supporting document is required when the request is longer than this (0 = always); null = never. */
            'attachment_required_over' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:366'],
            /** Document type used when the attachment is copied to the employee's documents on approval (D5). */
            'attachment_document_type_id' => [
                'sometimes', 'nullable', 'bail', 'uuid', Rule::exists('document_types', 'id'),
                // #14 / L-DOC1: never a system (coded) type: those documents are produced by the application only.
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (DocumentType::query()->whereKey($value)->whereNotNull('code')->exists()) {
                        $fail(__('documents.system_type'));
                    }
                },
            ],
            /** Managers cannot open the attachments nor read the reason (E5). */
            'attachment_restricted' => ['sometimes', 'boolean'],
            'min_notice_working_days' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:365'],
            'late_submission_working_days' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:365'],
            'same_day_only' => ['sometimes', 'boolean'],
            'start_after_today' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, mixed> */
    public function typeAttributes(): array
    {
        return $this->validated();
    }
}
