<?php

declare(strict_types=1);

namespace Modules\Custody\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Custody\Enums\CustodyCondition;
use Modules\Custody\Models\Room;
use Modules\Identity\Models\User;
use Modules\Store\Actions\SaveStoreItem;
use Modules\Store\Enums\StoreItemKind;
use Modules\Store\Enums\StoreUnit;
use Modules\Store\Models\Handover;
use Modules\Store\Models\StoreCategory;
use Modules\Store\Models\StoreItem;
use Modules\Store\Services\HandoverService;
use Modules\Store\Services\Quantity;

/**
 * R4-2: HR registers what is already in a room, without stock (a registration handover). Each line names a catalog
 * item (`item_id`, active and returnable) or an `item_name`: an active item with exactly that Arabic or English name,
 * else a NEW returnable item (category "عام", unit piece, zero stock; audited as any item). All or nothing.
 */
final readonly class RegisterRoomContents
{
    private const string DEFAULT_CATEGORY = 'عام';

    public function __construct(
        private HandoverService $handovers,
        private SaveStoreItem $saveItem,
    ) {}

    /** @param  list<array{item_id: string|null, item_name: string|null, quantity: string, condition: CustodyCondition, serial: string|null, notes: string|null}>  $lines */
    public function handle(Room $room, array $lines, User $actor): Handover
    {
        return DB::transaction(fn (): Handover => $this->handovers->registration($room, $this->prepare($lines), $actor));
    }

    /**
     * Resolves each line's item (catalog item, or by exact name, creating a returnable item when unknown) and checks
     * its quantity. Also used for an employee's registration (RegisterEmployeeCustody, V54). Call inside a transaction.
     *
     * @param  list<array{item_id: string|null, item_name: string|null, quantity: string, condition: CustodyCondition, serial: string|null, notes: string|null}>  $lines
     * @return list<array{item: StoreItem, quantity: string, condition: CustodyCondition, serial: string|null, notes: string|null}>
     */
    public function prepare(array $lines): array
    {
        $prepared = [];

        foreach ($lines as $i => $line) {
            $item = $line['item_id'] !== null ? $this->existing($line['item_id'], $i) : $this->named((string) $line['item_name']);

            $prepared[] = [
                'item' => $item,
                'quantity' => Quantity::valid($item, $line['quantity'], "lines.{$i}.quantity"),
                'condition' => $line['condition'],
                'serial' => $line['serial'],
                'notes' => $line['notes'],
            ];
        }

        return $prepared;
    }

    private function existing(string $itemId, int $i): StoreItem
    {
        $item = StoreItem::query()->where('is_active', true)->find($itemId);

        if (! $item instanceof StoreItem) {
            throw ValidationException::withMessages(["lines.{$i}.item_id" => __('store.item_inactive')]);
        }

        if (! $item->isReturnable()) {
            throw ValidationException::withMessages(["lines.{$i}.item_id" => __('custody.registration_not_returnable')]);
        }

        return $item;
    }

    /** The active returnable item with exactly this name, or a new one (R4-2: created on the fly, zero stock). */
    private function named(string $name): StoreItem
    {
        $name = trim($name);
        $item = StoreItem::query()->where('is_active', true)->where('kind', StoreItemKind::Returnable)
            ->where(fn ($query) => $query->where('name_ar', $name)->orWhere('name_en', $name))
            ->orderBy('id')->first();

        if ($item instanceof StoreItem) {
            return $item;
        }

        $category = StoreCategory::query()->where('name_ar', self::DEFAULT_CATEGORY)->orderBy('id')->value('id')
            ?? StoreCategory::query()->create(['name_ar' => self::DEFAULT_CATEGORY, 'is_active' => true])->id;

        return $this->saveItem->handle(null, [
            'category_id' => $category,
            'name_ar' => $name,
            'unit' => StoreUnit::Piece,
            'kind' => StoreItemKind::Returnable,
            'track_serials' => false,
            'min_stock' => '0',
        ]);
    }
}
