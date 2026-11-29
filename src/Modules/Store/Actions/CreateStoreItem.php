<?php

declare(strict_types=1);

namespace Modules\Store\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Store\Enums\StockMovementType;
use Modules\Store\Models\StoreItem;

/**
 * V43: creates a catalog item and, optionally, its opening quantity in one step (all or nothing). The quantity is a
 * receipt when the actor receives stock (storekeeper), otherwise an adjustment in with a fixed reason (HR,
 * `store.adjust_stock`); the request checks that the actor holds one of the two.
 */
final readonly class CreateStoreItem
{
    public function __construct(private SaveStoreItem $save, private ReceiveStock $receive) {}

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $serials
     *
     * @throws ValidationException
     */
    public function handle(array $attributes, ?string $quantity, array $serials, User $actor): StoreItem
    {
        return DB::transaction(function () use ($attributes, $quantity, $serials, $actor): StoreItem {
            $item = $this->save->handle(null, $attributes);

            if ($quantity === null || $quantity === '' || (float) $quantity === 0.0) {
                return $item;
            }

            try {
                if ($actor->can(Permission::StoreReceiveStock->value)) {
                    $this->receive->handle($item, $quantity, $serials, $actor);
                } else {
                    $this->receive->handle($item, $quantity, $serials, $actor, StockMovementType::AdjustmentIn, reason: __('store.initial_stock_reason'));
                }
            } catch (ValidationException $e) {
                // The form's fields are `initial_quantity` / `initial_serial_numbers`.
                $errors = [];
                foreach ($e->errors() as $field => $messages) {
                    $errors[match ($field) {
                        'quantity' => 'initial_quantity',
                        'serial_numbers' => 'initial_serial_numbers',
                        default => $field,
                    }] = $messages;
                }

                throw ValidationException::withMessages($errors);
            }

            return $item->refresh()->load('category');
        });
    }
}
