<?php

declare(strict_types=1);

namespace Modules\Store\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Employees\Models\Employee;

/**
 * V25: exactly what the picker shows; nothing else about the employee.
 *
 * @mixin Employee
 */
final class StoreRecipientResource extends JsonResource
{
    /** @return array{id: string, name: string, employee_number: string, department: array{id: string, name: string}} */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            /** In the request language (English falls back to Arabic). */
            'name' => $this->translatedName(),
            'employee_number' => $this->employee_number,
            'department' => ['id' => $this->department->id, 'name' => $this->department->name],
        ];
    }
}
