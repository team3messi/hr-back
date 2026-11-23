<?php

declare(strict_types=1);

namespace Modules\Employees\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Employees\Models\Employee;

/**
 * B2-2: one picker option: id, number and name only.
 *
 * @mixin Employee
 */
final class EmployeeOptionResource extends JsonResource
{
    /** @return array{id: string, employee_number: string, name: string} */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'employee_number' => $this->employee_number,
            /** In the request language (English when available and requested). */
            'name' => $this->translatedName(),
        ];
    }
}
