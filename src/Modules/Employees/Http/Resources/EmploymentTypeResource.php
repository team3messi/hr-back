<?php

declare(strict_types=1);

namespace Modules\Employees\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Employees\Models\EmploymentTypeRecord;
use Modules\Employees\Services\EmploymentTypeUsage;

/** @mixin EmploymentTypeRecord */
final class EmploymentTypeResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            /** The value employees, contracts and leave entitlements store. */
            'code' => $this->code,
            /** In the request language. */
            'name' => $this->resource->name(),
            'name_ar' => $this->name_ar,
            'name_en' => $this->name_en,
            /** Contracts of this type need an end date. */
            'requires_end_date' => $this->requires_end_date,
            /** false = cancelled: not offered for new records. */
            'is_active' => $this->is_active,
            /**
             * A used type is cancelled instead of deleted.
             *
             * @var bool
             */
            'in_use' => app(EmploymentTypeUsage::class)->isUsed($this->code),
        ];
    }
}
