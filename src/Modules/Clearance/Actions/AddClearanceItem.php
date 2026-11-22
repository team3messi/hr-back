<?php

declare(strict_types=1);

namespace Modules\Clearance\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Clearance\Enums\ClearanceItemKind;
use Modules\Clearance\Models\Clearance;
use Modules\Clearance\Models\ClearanceItem;
use Modules\Clearance\Services\ClearanceItems;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;

/** HR adds a manual item; a complete clearance becomes reopened (Q-CL3). Audited (the note is hidden from non-HR, V11). */
final readonly class AddClearanceItem
{
    public function __construct(private ClearanceItems $items, private AuditLogger $audit) {}

    public function handle(Clearance $clearance, User $actor, string $title, ?string $note): ClearanceItem
    {
        return DB::transaction(function () use ($clearance, $actor, $title, $note): ClearanceItem {
            $clearance = $this->items->lock($clearance);
            $item = $this->items->addPending($clearance, ClearanceItemKind::Manual, null, $title, $note);

            $this->audit->record(AuditAction::Created, $item, new: ['clearance_id' => $clearance->id, 'kind' => $item->kind->value, 'title' => $title, 'note' => $note], meta: [
                'operation' => 'clearance_item_added', 'clearance_status' => $clearance->status->value,
            ], actorUserId: $actor->id);

            return $item;
        });
    }
}
