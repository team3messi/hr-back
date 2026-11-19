<?php

declare(strict_types=1);

namespace Modules\Custody\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Custody\Enums\CountStatus;
use Modules\Custody\Models\InventoryCount;
use Modules\Identity\Models\User;

/** Submits an OPEN count for Administration's review; every line must have a counted quantity (K7). */
final class SubmitInventoryCount
{
    public function handle(InventoryCount $count, User $counter, ?string $notes): InventoryCount
    {
        return DB::transaction(function () use ($count, $counter, $notes): InventoryCount {
            $locked = InventoryCount::query()->lockForUpdate()->findOrFail($count->id);

            if ($locked->status !== CountStatus::Open) {
                throw ValidationException::withMessages(['count' => __('custody.count_not_open')]);
            }

            if ($locked->lines()->whereNull('counted_quantity')->exists()) {
                throw ValidationException::withMessages(['lines' => __('custody.count_incomplete')]);
            }

            $locked->update([
                'status' => CountStatus::Submitted,
                'counted_by_employee_id' => $counter->employee_id,
                'submitted_at' => now(),
                'notes' => $notes,
            ]);

            return $locked->load('lines.record');
        });
    }
}
