<?php

declare(strict_types=1);

namespace Modules\Store\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Custody\Contracts\CustodyRegistry;
use Modules\Custody\Models\CustodyRecord;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;
use Modules\Store\Enums\StoreItemKind;
use Modules\Store\Models\HandoverLine;
use Modules\Store\Models\StoreItem;
use Modules\Store\Services\Quantity;

/**
 * Creates or updates a catalog item (K4). Serial tracking only for returnable items. Once an item has stock
 * movements its unit, kind and serial tracking can no longer change (they define the existing stock). The one
 * exception: a CONSUMABLE item may become RETURNABLE when the caller confirms (`$convertToCustody`); everything already
 * handed out then becomes custody of its recipients, all in one transaction (without the confirmation: 422 `kind`).
 */
final class SaveStoreItem
{
    private const array LOCKED_AFTER_MOVEMENTS = ['unit', 'kind', 'track_serials'];

    public function __construct(
        private readonly CustodyRegistry $custody,
        private readonly AuditLogger $audit,
    ) {}

    /** @param  array<string, mixed>  $attributes */
    public function handle(?StoreItem $item, array $attributes, bool $convertToCustody = false): StoreItem
    {
        $item ??= new StoreItem(['is_active' => true, 'track_serials' => false, 'min_stock' => '0']);
        $wasConsumable = $item->exists && $item->kind === StoreItemKind::Consumable;
        $item->fill($attributes);

        $errors = [];
        $converting = false;

        if ($item->exists && $item->movements()->exists()) {
            foreach (self::LOCKED_AFTER_MOVEMENTS as $field) {
                if (! $item->isDirty($field)) {
                    continue;
                }

                if ($field === 'kind' && $convertToCustody && $wasConsumable && $item->kind === StoreItemKind::Returnable) {
                    $converting = true;

                    continue;
                }

                $errors[$field] = __('store.locked_after_movements');
            }
        }

        if ($item->track_serials && $item->kind !== StoreItemKind::Returnable) {
            $errors['track_serials'] = __('store.serials_returnable_only');
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        if ($item->isDirty('min_stock')) {
            $item->min_stock = Quantity::valid($item, $item->min_stock, 'min_stock', allowZero: true);
        }

        if ($converting) {
            DB::transaction(function () use ($item): void {
                $item->save();
                $opened = $this->openCustodyForHandedOut($item);
                $this->audit->record(AuditAction::Updated, $item, meta: ['operation' => 'convert_to_returnable', 'custody_records_opened' => $opened]);
            });

            return $item->refresh()->load('category');
        }

        $item->save();

        // Reload database defaults (current_stock 0, below_min_alerted false) and the casts.
        return $item->refresh()->load('category');
    }

    /**
     * Every handover line of the item that has no custody record yet becomes custody of its recipient (opened on the
     * day it was handed over). Returns how many records were opened.
     */
    private function openCustodyForHandedOut(StoreItem $item): int
    {
        $opened = 0;

        HandoverLine::query()
            ->where('item_id', $item->id)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from((new CustodyRecord)->getTable())->whereColumn('handover_line_id', 'handover_lines.id'))
            ->with('handover')
            ->orderBy('id')
            ->each(function (HandoverLine $line) use (&$opened): void {
                $this->custody->open($line);
                $opened++;
            });

        return $opened;
    }
}
