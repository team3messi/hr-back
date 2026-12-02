<?php

declare(strict_types=1);

namespace Modules\Leave\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Leave\Services\Balance;

/**
 * One leave type's balance at a date. Days, or minutes for hourly leave (monthly quota: `month` is set
 * and only entitlement / used / pending / remaining matter). `remaining` = opening + accrued + granted + carried_over −
 * forfeited − paid_out − moved_to_next_year + adjustments − used − pending (hourly: entitlement − used − pending).
 *
 * @property Balance $resource
 */
final class BalanceResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $b = $this->resource;

        return [
            'leave_type' => [
                'id' => $b->type->id,
                'code' => $b->type->code,
                'name' => $b->type->name,
                'unit' => $b->type->unit,
                'balance_mode' => $b->type->balance_mode,
            ],
            'year' => $b->year,
            /** Hourly leave only (the quota month). */
            'month' => $b->month,
            /** Y-m-d the balance is computed at. */
            'date' => $b->at->toDateString(),
            /** Annual entitlement in effect (days), or the month's quota (minutes), after pro-rating. */
            'entitlement' => $b->entitlement,
            'opening' => $b->opening,
            /** Monthly accruals usable at the date (posted plus projected). */
            'accrued' => $b->accrued,
            'granted' => $b->granted,
            'carried_over' => $b->carriedOver,
            'forfeited' => $b->forfeited,
            'moved_to_next_year' => $b->movedToNextYear,
            /** V53: days of the closed year taken as a payout (pending or approved HR approval). */
            'paid_out' => $b->paidOut,
            /** Manual adjustments and correction refunds (signed). */
            'adjustments' => $b->adjustments,
            /** Approved and completed leave of the year (month for hourly). */
            'used' => $b->used,
            /** Pending requests (they reserve balance). Same value as `pending` (kept for compatibility). */
            'reserved' => $b->reserved,
            /** Same value as `remaining` (kept for compatibility). */
            'available' => $b->available,
            /** BE-07: the days (minutes for hourly leave) of the pending requests, deducted from `remaining`. */
            'pending' => $b->reserved,
            /**
             * BE-07: what can still be requested. Days: opening + accrued + granted + carried_over − forfeited − paid_out −
             * moved_to_next_year + adjustments − used − pending. Hourly leave (a month's quota): entitlement − used −
             * pending.
             */
            'remaining' => $b->available,
        ];
    }
}
