<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Performance\Models\PerformanceCycle;

/**
 * A cycle row as the open-cycle job creates it (no forms, no criteria snapshot yet): call
 * Modules\Performance\Actions\OpenEvaluationForms to open its forms.
 *
 * @extends Factory<PerformanceCycle>
 */
class PerformanceCycleFactory extends Factory
{
    protected $model = PerformanceCycle::class;

    public function definition(): array
    {
        $month = now()->subMonthNoOverflow();

        return [
            'year' => $month->year,
            'month' => $month->month,
            'opened_at' => null,
            'deadline_on' => now()->startOfMonth()->addDays(3)->toDateString(),
            'escalation_on' => now()->startOfMonth()->addDays(4)->toDateString(),
            'criteria_snapshot' => null,
        ];
    }

    public function forMonth(int $year, int $month): static
    {
        return $this->state(['year' => $year, 'month' => $month]);
    }
}
