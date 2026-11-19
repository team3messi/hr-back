<?php

declare(strict_types=1);

namespace Modules\Custody\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Custody\Enums\CountStatus;
use Modules\Custody\Models\InventoryCount;
use Modules\Identity\Models\User;

/**
 * Administration reviews a SUBMITTED count (K7). Discrepancies are resolved with the existing actions (write-off,
 * return); the review itself changes no custody (C4).
 */
final class ReviewInventoryCount
{
    public function handle(InventoryCount $count, User $admin, ?string $notes): InventoryCount
    {
        return DB::transaction(function () use ($count, $admin, $notes): InventoryCount {
            $locked = InventoryCount::query()->lockForUpdate()->findOrFail($count->id);

            if ($locked->status !== CountStatus::Submitted) {
                throw ValidationException::withMessages(['count' => __('custody.count_not_submitted')]);
            }

            $locked->update([
                'status' => CountStatus::Reviewed,
                'reviewed_by_user_id' => $admin->id,
                'reviewed_at' => now(),
                'notes' => trim(($locked->notes ?? '')."\n".($notes ?? '')) ?: null,
            ]);

            return $locked->load('lines.record');
        });
    }
}
