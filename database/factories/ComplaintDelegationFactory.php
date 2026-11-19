<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Complaints\Enums\ComplaintChannel;
use Modules\Complaints\Models\ComplaintDelegation;
use Modules\Identity\Models\User;

/**
 * @extends Factory<ComplaintDelegation>
 */
class ComplaintDelegationFactory extends Factory
{
    protected $model = ComplaintDelegation::class;

    /** A CEO-channel delegation in force today and for the next 6 days. The delegator should hold the ceo role. */
    public function definition(): array
    {
        return [
            'channel' => ComplaintChannel::Ceo,
            'delegator_user_id' => User::factory(),
            'delegate_user_id' => User::factory(),
            'starts_on' => now()->toDateString(),
            'ends_on' => now()->addDays(6)->toDateString(),
            'reason' => null,
        ];
    }

    public function ownerChannel(): static
    {
        return $this->state(['channel' => ComplaintChannel::Owner]);
    }

    public function revoked(): static
    {
        return $this->state(fn (array $attributes): array => ['revoked_at' => now(), 'revoked_by_user_id' => $attributes['delegator_user_id']]);
    }
}
