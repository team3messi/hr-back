<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Workflow\Enums\ApproverKind;
use Modules\Workflow\Models\ApprovalChain;
use Modules\Workflow\Models\ApprovalChainStep;

/**
 * @extends Factory<ApprovalChainStep>
 */
class ApprovalChainStepFactory extends Factory
{
    protected $model = ApprovalChainStep::class;

    public function definition(): array
    {
        return [
            'approval_chain_id' => ApprovalChain::factory(),
            'position' => 1,
            'approver_kind' => ApproverKind::DepartmentManager,
            'approver_role' => null,
            'label_ar' => 'بانتظار رئيس القسم',
            'label_en' => 'Awaiting department manager',
            'reminder_after_working_days' => 2,
            'escalate_after_working_days' => 3,
        ];
    }

    public function managerStep(): static
    {
        return $this->state([
            'approver_kind' => ApproverKind::DepartmentManager,
            'approver_role' => null,
            'label_ar' => 'بانتظار رئيس القسم',
            'label_en' => 'Awaiting department manager',
            'reminder_after_working_days' => 2,
            'escalate_after_working_days' => 3,
        ]);
    }

    /** A final role step: reminder after 2 working days, never escalates (D11). */
    public function roleStep(string $role = 'hr'): static
    {
        return $this->state([
            'approver_kind' => ApproverKind::Role,
            'approver_role' => $role,
            'label_ar' => 'بانتظار '.$role,
            'label_en' => 'Awaiting '.$role,
            'reminder_after_working_days' => 2,
            'escalate_after_working_days' => null,
        ]);
    }
}
