<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Custody\Models\DepartmentCustodyFollower;

/** @mixin DepartmentCustodyFollower */
final class FollowerResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'department_id' => $this->department_id,
            'employee' => $this->whenLoaded('employee', fn (): array => ['id' => $this->employee->id, 'name' => $this->employee->translatedName()]),
            'appointed_by_user_id' => $this->appointed_by_user_id,
            'appointed_at' => $this->appointed_at->toIso8601String(),
        ];
    }
}
