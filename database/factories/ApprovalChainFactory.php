<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Workflow\Enums\RequestType;
use Modules\Workflow\Models\ApprovalChain;
use Modules\Workflow\Models\ApprovalChainStep;

/**
 * @extends Factory<ApprovalChain>
 */
class ApprovalChainFactory extends Factory
{
    protected $model = ApprovalChain::class;

    public function definition(): array
    {
        return [
            'request_type' => RequestType::AdministrativeNeed,
            'name_ar' => 'مسار '.fake()->unique()->numerify('###'),
            'name_en' => 'Chain '.fake()->unique()->numerify('###'),
            'is_active' => true,
        ];
    }

    public function forType(RequestType $type): static
    {
        return $this->state(['request_type' => $type]);
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }

    /** The default shape: department manager (remind 2, escalate 3) → $role (remind 2, no escalation). */
    public function managerThenRole(string $role = 'hr'): static
    {
        return $this->afterCreating(function (ApprovalChain $chain) use ($role): void {
            ApprovalChainStep::factory()->for($chain, 'chain')->managerStep()->create(['position' => 1]);
            ApprovalChainStep::factory()->for($chain, 'chain')->roleStep($role)->create(['position' => 2]);
        });
    }
}
