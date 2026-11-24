<?php

declare(strict_types=1);

namespace Modules\Workflow\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Modules\Identity\Enums\Role;
use Modules\Workflow\Enums\ApproverKind;
use Modules\Workflow\Models\ApprovalChain;

final class SyncApprovalChainStepsRequest extends FormRequest
{
    /** Roles a chain step may go to: HR only (V29: the CEO and the Deputy CEO are never in an approval chain). */
    public const array STEP_ROLES = [Role::Hr->value];

    public function authorize(): bool
    {
        return Gate::allows('update', ApprovalChain::class);
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            /** The new steps, in order (position = array order). At least one. */
            'steps' => ['required', 'array', 'min:1', 'max:10'],
            'steps.*.approver_kind' => ['required', Rule::enum(ApproverKind::class)],
            /** Required for `role` steps: hr (V29: never ceo / deputy_ceo); not allowed for `department_manager` steps. */
            'steps.*.approver_role' => [
                'required_if:steps.*.approver_kind,'.ApproverKind::Role->value,
                'prohibited_if:steps.*.approver_kind,'.ApproverKind::DepartmentManager->value,
                'nullable', 'string', Rule::in(self::STEP_ROLES),
            ],
            'steps.*.label_ar' => ['required', 'string', 'max:255'],
            'steps.*.label_en' => ['sometimes', 'nullable', 'string', 'max:255'],
            /** Working days before the approver is reminded (null = never). */
            'steps.*.reminder_after_working_days' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:60'],
            /** Working days before escalation to the next manager up; department_manager steps only (D11). Must be more than the reminder days. */
            'steps.*.escalate_after_working_days' => [
                'sometimes', 'nullable', 'integer', 'min:1', 'max:60',
                'prohibited_if:steps.*.approver_kind,'.ApproverKind::Role->value,
            ],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        $message = __('workflow.chain_role_not_allowed');

        return ['steps.*.approver_role.in' => is_string($message) ? $message : 'workflow.chain_role_not_allowed'];
    }

    /** @return list<\Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach ($this->array('steps') as $index => $step) {
                $remind = is_array($step) ? ($step['reminder_after_working_days'] ?? null) : null;
                $escalate = is_array($step) ? ($step['escalate_after_working_days'] ?? null) : null;

                if (is_numeric($remind) && is_numeric($escalate) && $remind >= $escalate) {
                    $validator->errors()->add("steps.{$index}.escalate_after_working_days", __('workflow.escalate_after_reminder'));
                }
            }
        }];
    }

    /**
     * The validated steps, in order.
     *
     * @return list<array{approver_kind: string, approver_role: string|null, label_ar: string, label_en: string|null, reminder_after_working_days: int|null, escalate_after_working_days: int|null}>
     */
    public function steps(): array
    {
        $steps = [];

        foreach ($this->array('steps') as $step) {
            $field = fn (string $key): mixed => is_array($step) ? ($step[$key] ?? null) : null;
            $string = fn (string $key): ?string => is_string($field($key)) && $field($key) !== '' ? $field($key) : null;
            $int = fn (string $key): ?int => is_numeric($field($key)) ? intval($field($key)) : null;

            $steps[] = [
                'approver_kind' => $string('approver_kind') ?? '',
                'approver_role' => $string('approver_role'),
                'label_ar' => $string('label_ar') ?? '',
                'label_en' => $string('label_en'),
                'reminder_after_working_days' => $int('reminder_after_working_days'),
                'escalate_after_working_days' => $int('escalate_after_working_days'),
            ];
        }

        return $steps;
    }
}
