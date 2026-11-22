<?php

declare(strict_types=1);

namespace Modules\Clearance\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Clearance\Enums\ClearanceItemStatus;
use Modules\Clearance\Models\Clearance;
use Modules\Clearance\Models\ClearanceItem;
use Modules\Clearance\Services\ClearanceItems;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;

/**
 * HR marks a pending item done / not applicable. Custody, custody-follower and evaluator items are closed only by
 * their own flows (422 here). Audited (the note is hidden from non-HR, V11).
 */
final readonly class ResolveClearanceItem
{
    public function __construct(private ClearanceItems $items, private AuditLogger $audit) {}

    public function handle(Clearance $clearance, ClearanceItem $item, User $actor, ClearanceItemStatus $status, ?string $note): ClearanceItem
    {
        return DB::transaction(function () use ($clearance, $item, $actor, $status, $note): ClearanceItem {
            $this->items->lock($clearance);
            $item = ClearanceItem::query()->whereKey($item->id)->where('clearance_id', $clearance->id)->firstOrFail();

            if ($item->kind->closedByOwnFlow()) {
                throw ValidationException::withMessages(['item' => __($item->kind->ownFlowMessage())]);
            }

            if ($item->status !== ClearanceItemStatus::Pending) {
                throw ValidationException::withMessages(['item' => __('clearance.item_not_pending')]);
            }

            $this->items->resolve($item, $status, $note, $actor);

            $this->audit->record(AuditAction::Updated, $item, old: ['status' => ClearanceItemStatus::Pending->value], new: ['status' => $status->value, 'note' => $note], meta: [
                'operation' => 'clearance_item_resolved', 'clearance_id' => $clearance->id, 'kind' => $item->kind->value,
            ], actorUserId: $actor->id);

            return $item;
        });
    }
}
