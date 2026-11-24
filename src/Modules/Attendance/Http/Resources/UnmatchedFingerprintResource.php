<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Resources;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One fingerprint ID with unmatched (not voided) punches.
 *
 * @property array{fingerprint_id: string, punches_count: int, first_punched_at: CarbonImmutable, last_punched_at: CarbonImmutable} $resource
 */
final class UnmatchedFingerprintResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'fingerprint_id' => $this->resource['fingerprint_id'],
            /**
             * @var int
             */
            'punches_count' => $this->resource['punches_count'],
            'first_punched_at' => $this->resource['first_punched_at']->toIso8601String(),
            'last_punched_at' => $this->resource['last_punched_at']->toIso8601String(),
        ];
    }
}
