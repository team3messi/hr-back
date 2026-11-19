<?php

declare(strict_types=1);

namespace Modules\Workflow\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Employees\Models\Employee;

/**
 * Minimal employee reference used in workflow responses.
 *
 * @mixin Employee
 */
final class EmployeeSummaryResource extends JsonResource
{
    /** @return array{id: string, employee_number: string, full_name: string} */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'employee_number' => $this->employee_number,
            /** In the request language (English when available and requested). */
            'full_name' => $this->translatedName(),
        ];
    }
}
