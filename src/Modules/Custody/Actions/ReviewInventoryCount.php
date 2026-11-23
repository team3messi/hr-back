<?php

declare(strict_types=1);

namespace Modules\Custody\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Custody\Enums\CountStatus;
use Modules\Custody\Enums\CustodyCondition;
use Modules\Custody\Enums\CustodyStatus;
use Modules\Custody\Models\CustodyRecord;
use Modules\Custody\Models\InventoryCount;
use Modules\Custody\Services\RoomCountDifferences;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;

/**
 * Administration reviews a SUBMITTED count (K7). Quantity discrepancies are resolved with the existing actions
 * (write-off, return, registration); the review records them and changes no quantity (C4).
 *
 * R6: reviewing a room count applies its CONDITION differences, for each record whose counted quantity is the expected
 * one: one condition → the record takes it; several → the record keeps one and the rest are split off (SplitCustody,
 * audited). A record that cannot be changed (no longer open, partly returned …) is left as is and listed in the audit.
 */
final readonly class ReviewInventoryCount
{
    public function __construct(private RoomCountDifferences $differences, private SplitCustody $split, private AuditLogger $audit) {}

    public function handle(InventoryCount $count, User $admin, ?string $notes): InventoryCount
    {
        return DB::transaction(function () use ($count, $admin, $notes): InventoryCount {
            $locked = InventoryCount::query()->lockForUpdate()->findOrFail($count->id);

            if ($locked->status !== CountStatus::Submitted) {
                throw ValidationException::withMessages(['count' => __('custody.count_not_submitted')]);
            }

            if ($locked->room_id !== null) {
                $this->applyConditions($locked, $admin);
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

    private function applyConditions(InventoryCount $count, User $admin): void
    {
        $applied = [];
        $unapplied = [];
        $quantity = [];

        foreach ($this->differences->perRecord($count) as $recordId => $diff) {
            if ($diff['quantity_differs']) {
                $quantity[] = $recordId; // C4: HR resolves it with write-off / return / registration

                continue;
            }

            if (! $diff['condition_differs']) {
                continue;
            }

            try {
                DB::transaction(fn () => $this->recondition($recordId, $diff['conditions'], $diff['recorded'], $admin));
                $applied[] = $recordId;
            } catch (ValidationException) {
                $unapplied[] = $recordId;
            }
        }

        $this->audit->record(AuditAction::Updated, $count, meta: [
            'operation' => 'room_count_reviewed',
            'conditions_applied' => $applied,
            'conditions_not_applied' => $unapplied,
            'quantity_differences' => $quantity,
        ], actorUserId: $admin->id);
    }

    /** @param  array<string, string>  $conditions  condition → counted quantity */
    private function recondition(string $recordId, array $conditions, ?string $recorded, User $admin): void
    {
        $record = CustodyRecord::query()->lockForUpdate()->find($recordId);

        // A part without a condition on a record without one cannot be applied (nothing to set).
        if (! $record instanceof CustodyRecord || $record->status !== CustodyStatus::Open || array_key_exists('', $conditions)) {
            throw ValidationException::withMessages(['custody' => __('custody.not_open')]);
        }

        $keep = $recorded !== null && array_key_exists($recorded, $conditions) ? $recorded : (string) array_key_first($conditions);

        if ($keep !== $recorded) {
            $record->update(['condition' => CustodyCondition::from($keep)]);
        }

        foreach ($conditions as $condition => $quantity) {
            if ($condition !== $keep) {
                $this->split->handle($record->refresh(), CustodyCondition::from($condition), $quantity, $admin);
            }
        }
    }
}
