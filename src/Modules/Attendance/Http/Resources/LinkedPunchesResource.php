<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The result of linking a fingerprint ID to an employee.
 *
 * @property array{employee_id: string|null, fingerprint_id: string, linked_punches: int, dates: list<string>} $resource
 */
final class LinkedPunchesResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            /** @var string|null The employee now holding the ID; null after an unlink. */
            'employee_id' => $this->resource['employee_id'],
            'fingerprint_id' => $this->resource['fingerprint_id'],
            /**
             * How many punches were assigned to the employee.
             *
             * @var int
             */
            'linked_punches' => $this->resource['linked_punches'],
            /** @var list<string> Y-m-d dates queued for recalculation. */
            'dates' => $this->resource['dates'],
        ];
    }
}
