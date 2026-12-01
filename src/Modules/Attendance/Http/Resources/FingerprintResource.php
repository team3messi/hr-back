<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Resources;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One fingerprint ID (the employee's number on the device) with its punches and the employee holding it.
 *
 * @property array{fingerprint_id: string, punches_count: int, first_punched_at: CarbonImmutable, last_punched_at: CarbonImmutable, employee: array{id: string, name: string, employee_number: string|null}|null} $resource
 */
final class FingerprintResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            /** As stored: leading zeros and spaces are ignored ('007' is '7'). */
            'fingerprint_id' => $this->resource['fingerprint_id'],
            /** @var int Stored device / import punches (not voided). */
            'punches_count' => $this->resource['punches_count'],
            /** ISO 8601 (Asia/Baghdad). */
            'first_punched_at' => $this->resource['first_punched_at']->toIso8601String(),
            'last_punched_at' => $this->resource['last_punched_at']->toIso8601String(),
            /** @var array{id: string, name: string, employee_number: string|null}|null The employee holding this ID, null when nobody does. */
            'employee' => $this->resource['employee'],
        ];
    }
}
