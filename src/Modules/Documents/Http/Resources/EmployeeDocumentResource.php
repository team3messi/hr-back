<?php

declare(strict_types=1);

namespace Modules\Documents\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Documents\Models\EmployeeDocument;
use Modules\Shared\Http\Resources\LoadsSummaries;
use Modules\Shared\Support\Summaries;

/** @mixin EmployeeDocument */
final class EmployeeDocumentResource extends JsonResource
{
    use LoadsSummaries;

    /** @return list<string> */
    protected static function summaryRelations(): array
    {
        return ['uploadedBy.employee'];
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $this->loadSummaries();

        return [
            'id' => $this->id,
            'employee_id' => $this->employee_id,
            'document_type_id' => $this->document_type_id,
            'document_type' => new DocumentTypeResource($this->whenLoaded('documentType')),
            'title' => $this->title,
            'original_name' => $this->original_name,
            'mime_type' => $this->mime_type,
            'size_bytes' => $this->size_bytes,
            /** Y-m-d or null. */
            'expires_on' => $this->expires_on?->toDateString(),
            'uploaded_by_user_id' => $this->uploaded_by_user_id,
            /** Summary (display fields only; null when you may not open it). */
            'uploaded_by' => Summaries::user($this->resource->uploadedBy, self::viewerOf($request)),
            'created_at' => $this->created_at?->toIso8601String(),
            /** Set when the document is soft-deleted (only visible with `trashed`). */
            'deleted_at' => $this->deleted_at?->toIso8601String(),
        ];
    }
}
