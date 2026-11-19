<?php

declare(strict_types=1);

namespace Modules\Store\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Identity\Models\User;
use Modules\Store\Actions\ReceiveStock;
use Modules\Store\Actions\RemoveStock;
use Modules\Store\Enums\StockMovementType;
use Modules\Store\Http\Requests\AdjustmentRequest;
use Modules\Store\Http\Requests\ReceiptRequest;
use Modules\Store\Http\Requests\WriteOffRequest;
use Modules\Store\Http\Resources\StockMovementResource;
use Modules\Store\Models\StoreItem;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * @tags Store: stock
 */
final class StockController
{
    /**
     * Receive stock.
     *
     * `store.receive_stock` (storekeeper). Serial-tracked items list one new serial per unit. Returns the movements.
     */
    public function receipt(ReceiptRequest $request, ReceiveStock $action): JsonResponse
    {
        $movements = $action->handle(
            StoreItem::query()->findOrFail($request->string('item_id')->toString()),
            $request->string('quantity')->toString(),
            $request->strings('serial_numbers'),
            $this->user($request),
            StockMovementType::Receipt,
            $request->optional('supplier'),
            $request->optional('reference_no'),
        );

        return StockMovementResource::collection($movements)->response()->setStatusCode(201);
    }

    /**
     * Adjust stock (count correction).
     *
     * `store.adjust_stock` (administration), reason required. `in` adds (new serials for tracked items), `out`
     * removes (the missing units become written_off); never below zero.
     */
    public function adjustment(AdjustmentRequest $request, ReceiveStock $receive, RemoveStock $remove): JsonResponse
    {
        $item = StoreItem::query()->findOrFail($request->string('item_id')->toString());
        $quantity = $request->string('quantity')->toString();
        $reason = $request->string('reason')->toString();

        $movements = $request->string('direction')->toString() === 'in'
            ? $receive->handle($item, $quantity, $request->strings('serial_numbers'), $this->user($request), StockMovementType::AdjustmentIn, reason: $reason)
            : $remove->handle($item, StockMovementType::AdjustmentOut, $quantity, $request->strings('unit_ids'), $reason, $this->user($request));

        return StockMovementResource::collection($movements)->response()->setStatusCode(201);
    }

    /**
     * Write off from stock.
     *
     * `custody.write_off` (administration), reason required (K8). Recorded in the stock ledger and the write-off
     * register; never below zero.
     */
    public function writeOff(WriteOffRequest $request, RemoveStock $action): JsonResponse
    {
        $movements = $action->handle(
            StoreItem::query()->findOrFail($request->string('item_id')->toString()),
            StockMovementType::WriteOff,
            $request->string('quantity')->toString(),
            $request->strings('unit_ids'),
            $request->string('reason')->toString(),
            $this->user($request),
        );

        return StockMovementResource::collection($movements)->response()->setStatusCode(201);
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
