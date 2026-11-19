<?php

declare(strict_types=1);

namespace Modules\Store\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Store\Enums\ItemRequestStatus;
use Modules\Store\Models\ItemRequest;
use Modules\Store\Models\ItemRequestLine;
use Modules\Store\Services\Decimal;
use Modules\Store\Services\Quantity;

/**
 * K5: before approving, the Administration (final step) decider may LOWER line quantities (0 ≤ approved ≤
 * requested), each with an optional note; nobody raises them. Who may do it is checked by the policy.
 */
final class LowerItemRequestLines
{
    /** @param  list<array{line_id: string, quantity: string, note?: string|null}>  $changes */
    public function handle(ItemRequest $request, array $changes): ItemRequest
    {
        DB::transaction(function () use ($request, $changes): void {
            $locked = ItemRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== ItemRequestStatus::Pending) {
                throw ValidationException::withMessages(['item_request' => __('store.request_not_pending')]);
            }

            /** @var array<string, ItemRequestLine> $lines */
            $lines = $locked->lines()->with('item')->get()->keyBy('id')->all();

            foreach ($changes as $i => $change) {
                $line = $lines[$change['line_id']] ?? null;

                if (! $line instanceof ItemRequestLine) {
                    throw ValidationException::withMessages(["lines.{$i}.line_id" => __('store.line_not_of_request')]);
                }

                $quantity = Quantity::valid($line->item, $change['quantity'], "lines.{$i}.quantity", allowZero: true);

                if (Decimal::cmp($quantity, $line->quantity_requested) > 0) {
                    throw ValidationException::withMessages(["lines.{$i}.quantity" => __('store.cannot_raise', ['requested' => Decimal::display($line->quantity_requested)])]);
                }

                $line->forceFill(['quantity_approved' => $quantity, 'approval_note' => $change['note'] ?? null])->save();
            }
        });

        return $request->refresh()->load(ShowItemRequest::RELATIONS);
    }
}
