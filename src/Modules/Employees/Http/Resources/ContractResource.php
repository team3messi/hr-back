<?php

declare(strict_types=1);

namespace Modules\Employees\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;
use Modules\Employees\Models\Contract;
use Modules\Employees\Models\ContractPhoto;
use Modules\Employees\Services\FinancialAttributeFilter;
use Modules\Identity\Models\User;

/**
 * @mixin Contract
 */
final class ContractResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $contract = $this->resource;
        $viewer = $request->user();

        return [
            'id' => $contract->id,
            'employee_id' => $contract->employee_id,
            /** Summary (display fields only). */
            'employee' => $this->whenLoaded('employee', fn (): ?array => $contract->employee === null ? null : [
                'id' => $contract->employee->id,
                'name' => $contract->employee->translatedName(),
                'employee_number' => $contract->employee->employee_number,
                'department' => ['id' => $contract->employee->department->id, 'name' => $contract->employee->department->name],
            ]),
            /** Contract type = employment type (S3). */
            'type' => $contract->type->value,
            'starts_on' => $contract->starts_on->toDateString(),
            /** Null = open-ended (allowed for permanent and part-time only). */
            'ends_on' => $contract->ends_on?->toDateString(),
            /** Whether a signed file exists; get it from `GET contracts/{id}/file`. */
            'has_file' => $contract->file_path !== null,
            'file_original_name' => $contract->file_original_name,
            /** @var list<array{id: string, name: string}> The contract's photos, in upload order; get each from `GET contracts/{id}/photos/{photo}`. */
            'photos' => $this->whenLoaded('photos', fn (): array => $contract->photos->map(fn (ContractPhoto $p): array => ['id' => $p->id, 'name' => $p->file_original_name])->values()->all()),
            'notes' => $contract->notes,
            /**
             * F6: salary in IQD (string decimal, e.g. "1500000.00", or null). Present only for the employee
             * themself and HR (`employees.view_financial`); ABSENT for every other viewer.
             *
             * @var string|null
             */
            'salary' => $this->when(
                app(FinancialAttributeFilter::class)->canView($viewer instanceof User ? $viewer : null, $contract->employee_id),
                fn (): ?string => $contract->salary,
            ),
            'created_by_user_id' => $contract->created_by_user_id,
            /** Summary {id, name}; null when there is none or you may not open that account (GET users/{id}). */
            'created_by' => $this->whenLoaded('createdBy', fn (): ?array => $contract->createdBy !== null && $viewer instanceof User && Gate::forUser($viewer)->allows('view', $contract->createdBy)
                ? ['id' => $contract->createdBy->id, 'name' => $contract->createdBy->employee?->translatedName() ?? $contract->createdBy->name]
                : null),
            'created_at' => $contract->created_at?->toIso8601String(),
            'updated_at' => $contract->updated_at?->toIso8601String(),
        ];
    }
}
