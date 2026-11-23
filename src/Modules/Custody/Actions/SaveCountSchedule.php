<?php

declare(strict_types=1);

namespace Modules\Custody\Actions;

use Modules\Custody\Models\InventoryCountSchedule;

/** Administration creates or updates a count schedule (K7). */
final class SaveCountSchedule
{
    /** @param  array<string, mixed>  $attributes  room_id, department_id, frequency, next_due_on, is_active */
    public function handle(?InventoryCountSchedule $schedule, array $attributes): InventoryCountSchedule
    {
        $schedule ??= new InventoryCountSchedule(['is_active' => true]);
        $schedule->fill($attributes)->save();

        return $schedule->load(['department', 'room']);
    }
}
