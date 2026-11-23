<?php

declare(strict_types=1);

namespace Modules\Requests\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of the unified requests feed (F2).
 *
 * @property array{type: string, id: string, employee: array{id: string, name: string}|null, status: string|null, submitted_at: string|null, leave_type: array{id: string|null, code: string|null, name: string, unit: string}|null, abilities: array{decide: bool, withdraw: bool, cancel: bool}} $resource
 */
final class FeedRowResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $row = $this->resource;

        return [
            /** leave_request | administrative_need | fingerprint_correction | item_request | memo | fault_report */
            'type' => $row['type'],
            'id' => $row['id'],
            /** The employee the request is about (the reporter of a fault report). */
            'employee' => $row['employee'],
            /** The request's own status. */
            'status' => $row['status'],
            /** ISO 8601 */
            'submitted_at' => $row['submitted_at'],
            /** Leave requests only (null otherwise); `{id: null, code: null, name: "Leave"}` when restricted for you (H-17). */
            'leave_type' => $row['leave_type'],
            /** F3: decide (an approval step awaits you), withdraw, cancel. */
            'abilities' => $row['abilities'],
        ];
    }
}
