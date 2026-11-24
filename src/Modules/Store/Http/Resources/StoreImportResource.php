<?php

declare(strict_types=1);

namespace Modules\Store\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Identity\Models\User;
use Modules\Store\Enums\StoreImportStatus;
use Modules\Store\Models\StoreImport;

/** @mixin StoreImport */
final class StoreImportResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var StoreImport $import */
        $import = $this->resource;
        $user = $request->user();
        $open = $user instanceof User && $user->can('update', $import);

        return [
            'id' => $import->id,
            /** A ready preview past its 30 minutes shows as expired. */
            'status' => $import->isExpired() ? StoreImportStatus::Expired->value : $import->status->value,
            /** store: the store workbook; rooms: the room inventory forms (rows' `sheet` = the sheet's 1-based index). */
            'template' => $import->template->value,
            'file_name' => $import->file_name,
            'file_size' => $import->file_size,
            'update_details' => $import->update_details,
            /**
             * Per sheet: total and the count of each row status; always an object (`{}` while empty), keyed by
             * items / handovers (store) or the 1-based sheet index as a string (rooms). Sent as an object, since
             * JsonResource re-indexes nested arrays with numeric keys into a list.
             *
             * @var array<string, array<string, int>>|null
             */
            'summary' => $import->summary === null ? null : (object) $import->summary,
            'failure' => $import->failure,
            'preview_ready_at' => $import->preview_ready_at?->toIso8601String(),
            'expires_at' => $import->expires_at?->toIso8601String(),
            'applied_at' => $import->applied_at?->toIso8601String(),
            'created_at' => $import->created_at->toIso8601String(),
            /** The preview rows (show / choices only). */
            'rows' => StoreImportRowResource::collection($this->whenLoaded('rows')),
            'abilities' => ['choose' => $open, 'confirm' => $open],
        ];
    }
}
