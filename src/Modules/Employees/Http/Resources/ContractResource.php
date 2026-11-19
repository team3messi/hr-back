<?php

declare(strict_types=1);

namespace Modules\Employees\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Employees\Models\Contract;

/**
 * @mixin Contract
 */
final class ContractResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $contract = $this->resource;

        return [
            'id' => $contract->id,
            'employee_id' => $contract->employee_id,
            /** Contract type = employment type (S3). */
            'type' => $contract->type,
            'starts_on' => $contract->starts_on->toDateString(),
            /** Null = open-ended (allowed for permanent and part-time only). */
            'ends_on' => $contract->ends_on?->toDateString(),
            /** Whether a signed file exists; get it from `GET contracts/{id}/file`. */
            'has_file' => $contract->file_path !== null,
            'file_original_name' => $contract->file_original_name,
            'notes' => $contract->notes,
            'created_by_user_id' => $contract->created_by_user_id,
            'created_at' => $contract->created_at?->toIso8601String(),
            'updated_at' => $contract->updated_at?->toIso8601String(),
        ];
    }
}
