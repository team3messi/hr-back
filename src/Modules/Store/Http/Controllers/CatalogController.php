<?php

declare(strict_types=1);

namespace Modules\Store\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Identity\Models\User;
use Modules\Store\Actions\CreateStoreItem;
use Modules\Store\Actions\ListItemMovements;
use Modules\Store\Actions\ListItemUnits;
use Modules\Store\Actions\ListStoreCategories;
use Modules\Store\Actions\ListStoreItems;
use Modules\Store\Actions\SaveStoreCategory;
use Modules\Store\Actions\SaveStoreItem;
use Modules\Store\Http\Requests\ListCategoriesRequest;
use Modules\Store\Http\Requests\ListItemsRequest;
use Modules\Store\Http\Requests\SaveCategoryRequest;
use Modules\Store\Http\Requests\SaveItemRequest;
use Modules\Store\Http\Requests\ViewStockRequest;
use Modules\Store\Http\Resources\StockMovementResource;
use Modules\Store\Http\Resources\StoreCategoryResource;
use Modules\Store\Http\Resources\StoreItemResource;
use Modules\Store\Http\Resources\StoreItemUnitResource;
use Modules\Store\Models\StoreCategory;
use Modules\Store\Models\StoreItem;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * @tags Store: catalog
 */
final class CatalogController
{
    /**
     * List store categories.
     *
     * Any logged-in user. By Arabic name.
     */
    public function categories(ListCategoriesRequest $request, ListStoreCategories $action): AnonymousResourceCollection
    {
        return StoreCategoryResource::collection($action->handle($request->activeFilter(), $request->perPage()));
    }

    /**
     * Create a category.
     *
     * `store.manage_catalog` (storekeeper, hr).
     */
    public function storeCategory(SaveCategoryRequest $request, SaveStoreCategory $action): StoreCategoryResource
    {
        /** @status 201 */
        return new StoreCategoryResource($action->handle(null, $request->validated()));
    }

    /**
     * Update a category.
     *
     * `store.manage_catalog`. Never deleted: deactivate it.
     */
    public function updateCategory(SaveCategoryRequest $request, StoreCategory $category, SaveStoreCategory $action): StoreCategoryResource
    {
        return new StoreCategoryResource($action->handle($category, $request->validated()));
    }

    /**
     * List catalog items.
     *
     * Any logged-in user. Everyone sees `availability` (available / out of stock); only `store.view_all` sees the
     * quantities and may filter items below their minimum (K4).
     */
    public function items(ListItemsRequest $request, ListStoreItems $action): AnonymousResourceCollection
    {
        return StoreItemResource::collection($action->handle(
            $this->user($request),
            $request->optional('category_id'),
            $request->optional('kind'),
            $request->has('is_active') ? $request->boolean('is_active') : null,
            $request->optional('search'),
            $request->boolean('below_min'),
            $request->perPage(),
        ));
    }

    /**
     * Show an item.
     *
     * Any logged-in user (quantities for `store.view_all` only).
     */
    public function item(StoreItem $item): StoreItemResource
    {
        return new StoreItemResource($item->load('category'));
    }

    /**
     * Create an item.
     *
     * `store.manage_catalog`. Serial tracking only for returnable items. V43: an optional `initial_quantity` (with
     * `initial_serial_numbers` for serial-tracked items) is put in stock in the same step, all or nothing: a receipt
     * for the storekeeper, an adjustment in for HR. It also needs `store.receive_stock` or `store.adjust_stock` (403).
     */
    public function storeItem(SaveItemRequest $request, CreateStoreItem $action): StoreItemResource
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        /** @status 201 */
        return new StoreItemResource($action->handle(
            $request->itemAttributes(),
            $request->optional('initial_quantity'),
            $request->strings('initial_serial_numbers'),
            $user,
        ));
    }

    /**
     * Update an item.
     *
     * `store.manage_catalog`. Unit, kind and serial tracking are locked once the item has stock movements, except consumable → returnable with
     * `convert_to_custody: true` (all or nothing: everything already handed out becomes custody of its recipients).
     * Never deleted: deactivate it.
     */
    public function updateItem(SaveItemRequest $request, StoreItem $item, SaveStoreItem $action): StoreItemResource
    {
        return new StoreItemResource($action->handle($item, $request->itemAttributes(), $request->convertsToCustody()));
    }

    /**
     * Serial units of an item.
     *
     * `store.view_all`. Filter by status (in_stock, in_custody, written_off).
     */
    public function units(ViewStockRequest $request, StoreItem $item, ListItemUnits $action): AnonymousResourceCollection
    {
        return StoreItemUnitResource::collection($action->handle($item, $request->optional('status'), $request->perPage()));
    }

    /**
     * Stock movements of an item.
     *
     * `store.view_all`. The append-only ledger, newest first, with the balance after each movement.
     */
    public function movements(ViewStockRequest $request, StoreItem $item, ListItemMovements $action): AnonymousResourceCollection
    {
        return StockMovementResource::collection($action->handle($item, $request->perPage()));
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        if (! $user instanceof User) {
            throw new AccessDeniedHttpException;
        }

        return $user;
    }
}
