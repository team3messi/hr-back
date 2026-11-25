<?php

declare(strict_types=1);

namespace Modules\HrImports\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\HrImports\Enums\HrImportStatus;
use Modules\HrImports\Models\HrImport;

/** @mixin HrImport */
final class HrImportResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            /** employees | opening-balances | contracts */
            'kind' => $this->kind,
            /** processing | preview_ready | applied | failed | expired */
            'status' => $this->status,
            'file_name' => $this->file_name,
            'as_of' => $this->as_of?->toDateString(),
            /** @var array{rows_total?: int, ok?: int, error?: int, needs_choice?: int, skipped?: int}|null */
            'summary' => $this->summary,
            'preview_ready_at' => $this->preview_ready_at?->toIso8601String(),
            'expires_at' => $this->expires_at?->toIso8601String(),
            'applied_at' => $this->applied_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            /** The preview rows in Excel row order; none once the import is applied (deleted with the file, FR-HI4), expired or pruned. */
            'rows' => HrImportRowResource::collection($this->whenLoaded('rows')),
            /** F3: true ⇔ PATCH choices / POST confirm answer 2xx now (a ready preview within its 30 minutes). */
            'abilities' => [
                'choose' => $this->status === HrImportStatus::PreviewReady && ! $this->resource->isExpired(),
                'confirm' => $this->status === HrImportStatus::PreviewReady && ! $this->resource->isExpired(),
            ],
        ];
    }
}
