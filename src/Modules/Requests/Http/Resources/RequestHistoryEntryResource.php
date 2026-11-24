<?php

declare(strict_types=1);

namespace Modules\Requests\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of an employee's request history.
 *
 * @property array{type: string, id: string, number: string|null, title: string|null, leave_type: array{id: string|null, code: string|null, name: string, unit: string}|null, period: array<string, string|null>|null, status: string, awaiting: string|null, submitted_at: string, submitted_by: array{id: string, name: string}|null, decision: array<string, mixed>|null, outcome: array<string, mixed>|null, path: string} $resource
 */
final class RequestHistoryEntryResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $row = $this->resource;

        return [
            /** leave | hourly_leave | administrative_need | item_request | fingerprint_correction | memo | fault_report */
            'type' => $row['type'],
            'id' => $row['id'],
            /**
             * MM-YYYY-NNNN for memos; null for types without a number.
             *
             * @var string|null
             */
            'number' => $row['number'],
            /**
             * Leave type name, need title, memo subject, fault item, "N items", fingerprint date.
             *
             * @var string|null
             */
            'title' => $row['title'],
            /**
             * Leave and hourly-leave rows, and leave memos: {id, code, name, unit}; a restricted type the viewer may not see is {id: null, code: null, name: "Leave", unit}. Null on other rows.
             *
             * @var array{id: string|null, code: string|null, name: string, unit: string}|null
             */
            'leave_type' => $row['leave_type'],
            /**
             * Dates (and times for hourly leave / fingerprint corrections), when the type has them.
             *
             * @var array{starts_on: string, ends_on: string|null, starts_at: string|null, ends_at: string|null}|null
             */
            'period' => $row['period'],
            /** The request's own status. */
            'status' => $row['status'],
            /**
             * The pending approval step's label (e.g. "Awaiting department manager"), or null.
             *
             * @var string|null
             */
            'awaiting' => $row['awaiting'],
            'submitted_at' => $row['submitted_at'],
            /**
             * Who submitted it (differs from the employee when on behalf).
             *
             * @var array{id: string, name: string}|null
             */
            'submitted_by' => $row['submitted_by'],
            /**
             * Final decision: result approved | rejected | cancelled | recorded (HR-recorded leave), note, decided_at, decided_by.
             *
             * @var array{result: 'approved'|'rejected'|'cancelled'|'recorded', note: string|null, decided_at: string|null, decided_by: array{id: string, name: string}|null}|null
             */
            'decision' => $row['decision'],
            /**
             * After the decision: completion note (needs), status note (fault reports), close note (item requests).
             *
             * @var array{note: string|null, at: string|null, by: array{id: string, name: string}|null}|null
             */
            'outcome' => $row['outcome'],
            /** hr-front path. */
            'path' => $row['path'],
        ];
    }
}
