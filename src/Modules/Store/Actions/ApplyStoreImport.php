<?php

declare(strict_types=1);

namespace Modules\Store\Actions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use LogicException;
use Modules\Clearance\Services\ClearanceItems;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;
use Modules\Store\Enums\RecipientType;
use Modules\Store\Enums\StockMovementType;
use Modules\Store\Enums\StoreImportStatus;
use Modules\Store\Enums\StoreItemKind;
use Modules\Store\Enums\StoreUnit;
use Modules\Store\Events\StoreImportApplied;
use Modules\Store\Jobs\ApplyStoreImportJob;
use Modules\Store\Models\StoreCategory;
use Modules\Store\Models\StoreImport;
use Modules\Store\Models\StoreItem;
use Modules\Store\Services\Decimal;
use Modules\Store\Services\HandoverService;
use Modules\Store\Services\Import\ImportPlan;
use Modules\Store\Services\Import\ImportRowError;
use Modules\Store\Services\Import\PlannedItem;
use Modules\Store\Services\Import\StoreImportValidator;
use Modules\Store\Services\StockLedger;

/**
 * Store workbook import, step 4 (docs/STORE_IMPORT_PLAN.md §3, D1–D9): applies a confirmed preview ALL OR NOTHING.
 *
 * In one transaction: the import row and every store item are locked (id order), the validator re-runs the whole
 * preview against the current data with the uploader's choices; any error (or a row still needing a choice) → 422
 * and nothing is written but the refreshed row statuses. Otherwise: unknown categories are created, new items are
 * created with their opening balance (a receipt naming the import, dated on the file), update_details changes the
 * descriptive fields of existing items only (D1, audited by the item), then the handovers are recorded oldest first
 * (HandoverService::imported: back-dated, acknowledged on paper, custody for returnable items only, D5/D6). The import
 * becomes `applied`, its file is deleted after commit, the apply is audited with its counts, and StoreImportApplied
 * (after commit) sends one custody summary per recipient.
 */
final readonly class ApplyStoreImport
{
    private const string DEFAULT_CATEGORY = 'عام';

    public function __construct(
        private StoreImportValidator $validator,
        private StockLedger $ledger,
        private HandoverService $handovers,
        private SaveStoreItem $saveItem,
        private AuditLogger $audit,
        private ClearanceItems $clearances,
        private ApplyRoomImport $rooms,
    ) {}

    /** Whether the confirm of $import runs as a queued job. */
    public static function queues(StoreImport $import): bool
    {
        return $import->rows()->count() > StoreImport::QUEUE_ABOVE_ROWS;
    }

    /**
     * The uploader's confirm: applied now (true), or, for a large import, marked `processing` and handed to the queued
     * job (false). An import already applied (or not ready) → 409.
     */
    public function confirm(StoreImport $import, User $actor): bool
    {
        if ($import->status === StoreImportStatus::Applied) {
            throw new HttpResponseException(response()->json(['message' => __('store.import_already_applied'), 'code' => 'import_already_applied'], 409));
        }

        if ($import->isRooms()) {
            // R10: a rooms workbook registers room contents (slave1's ApplyRoomImport); small files, applied inline.
            $this->rooms->handle($import, $actor);

            return true;
        }

        if (! self::queues($import)) {
            $this->handle($import, $actor);

            return true;
        }

        DB::transaction(function () use ($import): void {
            $locked = StoreImport::query()->whereKey($import->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== StoreImportStatus::PreviewReady) {
                throw new HttpResponseException(response()->json(['message' => __('store_import.import_not_ready'), 'code' => 'import_not_ready'], 409));
            }

            $locked->forceFill(['status' => StoreImportStatus::Processing])->save();
            ApplyStoreImportJob::dispatch($locked->id)->afterCommit();
        });

        return false;
    }

    /**
     * @param  bool  $queued  run by the queued job (the import is `processing` with a ready preview)
     *
     * @throws ValidationException the re-validation found errors (422, nothing applied)
     * @throws AuthorizationException a queued apply whose uploader may no longer import (L-SI1; the import failed)
     */
    public function handle(StoreImport $import, User $actor, bool $queued = false): StoreImport
    {
        /** @var list<ImportRowError> $errors */
        $errors = [];
        $refused = false;

        $applied = DB::transaction(function () use ($import, $actor, $queued, &$errors, &$refused): ?StoreImport {
            $locked = StoreImport::query()->whereKey($import->id)->lockForUpdate()->firstOrFail();
            $expected = $queued ? StoreImportStatus::Processing : StoreImportStatus::PreviewReady;

            if ($locked->status !== $expected || $locked->applied_at !== null) {
                throw new HttpResponseException(response()->json([
                    'message' => __('store_import.import_not_ready'),
                    'code' => 'import_not_ready',
                ], 409));
            }

            if ($queued && ! self::uploaderMayApply($actor, $locked)) {
                // L-SI1 (as M-12 for exports): the uploader lost the right (or the account) while the job waited. The
                // import fails for good, nothing is applied, the file goes.
                $refused = true;
                $path = $locked->file_path;
                $locked->forceFill(['status' => StoreImportStatus::Failed, 'failure' => 'uploader_forbidden', 'file_path' => null])->save();

                if ($path !== null) {
                    DB::afterCommit(fn (): bool => Storage::disk('local')->delete($path));
                }

                return null;
            }

            $this->ledger->lockItems(array_values(StoreItem::query()->withTrashed()->get(['id'])->map(fn (StoreItem $item): string => $item->id)->all()));

            $plan = $this->validator->plan($locked);

            if ($plan->errors !== []) {
                $errors = $plan->errors;

                if ($queued) {
                    $locked->forceFill(['status' => StoreImportStatus::PreviewReady])->save();
                }

                return null; // commit the refreshed row statuses only
            }

            return $this->apply($locked, $plan, $actor, $queued);
        });

        if ($refused) {
            throw new AuthorizationException(__('store.import_uploader_forbidden'));
        }

        if (! $applied instanceof StoreImport) {
            throw ValidationException::withMessages(self::messages($errors));
        }

        return $applied;
    }

    /**
     * Re-checked when a queued apply runs (L-SI1): an active account that may use the app (no pending password change)
     * and still holds `store.import` (a rooms import also `inventory.manage`).
     */
    public static function uploaderMayApply(User $uploader, StoreImport $import): bool
    {
        return $uploader->is_active
            && ! $uploader->must_change_password
            && $uploader->can(Permission::StoreImport->value)
            && (! $import->isRooms() || $uploader->can(Permission::InventoryManage->value));
    }

    /**
     * @param  list<ImportRowError>  $errors
     * @return array<string, list<string>> "<sheet>.<row>" => messages
     */
    public static function messages(array $errors): array
    {
        $messages = [];

        foreach ($errors as $error) {
            $messages["{$error->sheet}.{$error->row}"][] = $error->message;
        }

        return $messages === [] ? ['import' => [__('store.import_invalid')]] : $messages;
    }

    private function apply(StoreImport $import, ImportPlan $plan, User $actor, bool $queued): StoreImport
    {
        $counts = ['categories_created' => 0, 'items_created' => 0, 'items_updated' => 0, 'opening_receipts' => 0, 'handovers_created' => 0, 'custody_opened' => 0, 'consumable_handovers' => 0];
        /** @var array<int, StoreItem> $created items-sheet row → new item */
        $created = [];

        foreach ($plan->items as $planned) {
            $item = $planned->existingItemId === null
                ? $this->createItem($import, $planned, $actor, $counts)
                : $this->updateItem($planned, $counts);

            if ($planned->existingItemId === null) {
                $created[$planned->row] = $item;
            }
        }

        foreach ($plan->handovers as $planned) {
            $item = $planned->itemId !== null
                ? StoreItem::query()->findOrFail($planned->itemId)
                : ($planned->itemRow !== null ? ($created[$planned->itemRow] ?? null) : null);

            if (! $item instanceof StoreItem) {
                throw new LogicException("Import handover row {$planned->row} names no item.");
            }

            if ($planned->recipientType === RecipientType::Employee) {
                // D7 / §6.1: a terminated employee's imported custody joins their clearance. Open it first (no-op when it
                // exists or they are not terminated) so the custody-opened hook adds the item (and reopens a completed one).
                $this->clearances->open($planned->recipientId);
            }

            $this->handovers->imported($import->id, $planned->recipientType, $planned->recipientId, $planned->receivedByEmployeeId, $item, $planned->quantity, $planned->date, $actor, $planned->notes);
            $counts['handovers_created']++;
            $counts[$item->isReturnable() ? 'custody_opened' : 'consumable_handovers']++;
        }

        $path = $import->file_path;
        $import->forceFill(['status' => StoreImportStatus::Applied, 'applied_at' => now(), 'file_path' => null])->save();

        $this->audit->record(AuditAction::StoreImportApplied, $import, meta: [...$counts, 'store_import_id' => $import->id, 'queued' => $queued], actorUserId: $actor->id);

        if ($path !== null) {
            DB::afterCommit(fn (): bool => Storage::disk('local')->delete($path));
        }

        StoreImportApplied::dispatch($import->id, $queued);

        return $import;
    }

    /**
     * @param  array<string, int>  $counts
     */
    private function createItem(StoreImport $import, PlannedItem $planned, User $actor, array &$counts): StoreItem
    {
        $item = $this->saveItem->handle(null, [
            'category_id' => $this->category($planned->categoryName ?? self::DEFAULT_CATEGORY, $counts),
            'name_ar' => $planned->nameAr,
            'description' => $planned->notes,
            'unit' => $planned->unit ?? StoreUnit::Piece,
            'kind' => $planned->kind ?? StoreItemKind::Returnable,
            'track_serials' => $planned->trackSerials ?? false,
            'min_stock' => $planned->minStock ?? '0',
        ]);
        $counts['items_created']++;

        if ($planned->openingQuantity !== null && Decimal::cmp($planned->openingQuantity, '0') > 0) {
            $this->ledger->post($item, StockMovementType::Receipt, $planned->openingQuantity, $actor, [
                'store_import_id' => $import->id,
                'occurred_on' => ($planned->openingOn ?? now()->toImmutable())->toDateString(),
            ]);
            $counts['opening_receipts']++;
        }

        return $item;
    }

    /**
     * D1: descriptive fields only (never stock); audited by the item (Auditable).
     *
     * @param  array<string, int>  $counts
     */
    private function updateItem(PlannedItem $planned, array &$counts): StoreItem
    {
        $item = StoreItem::query()->findOrFail($planned->existingItemId);
        $attributes = array_filter([
            'category_id' => $planned->categoryName === null ? null : $this->category($planned->categoryName, $counts),
            'description' => $planned->notes,
            'unit' => $planned->unit,
            'kind' => $planned->kind,
            'track_serials' => $planned->trackSerials,
            'min_stock' => $planned->minStock,
        ], fn (mixed $value): bool => $value !== null);

        if ($attributes !== []) {
            $item = $this->saveItem->handle($item, $attributes);
            $counts['items_updated']++;
        }

        return $item;
    }

    /**
     * The category named $name (Arabic or English, exact), created when unknown (D9).
     *
     * @param  array<string, int>  $counts
     */
    private function category(string $name, array &$counts): string
    {
        $name = trim($name);
        $existing = StoreCategory::query()->where('name_ar', $name)->orWhere('name_en', $name)->orderBy('id')->value('id');

        if (is_string($existing)) {
            return $existing;
        }

        $counts['categories_created']++;

        return StoreCategory::query()->create(['name_ar' => $name, 'is_active' => true])->id;
    }
}
