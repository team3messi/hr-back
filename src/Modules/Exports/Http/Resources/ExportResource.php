<?php

declare(strict_types=1);

namespace Modules\Exports\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Exports\Models\Export;

/**
 * @mixin Export
 */
final class ExportResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            /** A list key or report key of GET exports/catalog. */
            'list' => $this->list_key->value,
            /** @var 'xlsx'|'pdf' */
            'format' => $this->format->value,
            /**
             * queued → running → done (expired 24 h later), or failed.
             *
             * @var 'queued'|'running'|'done'|'failed'|'expired'
             */
            'status' => $this->currentStatus()->value,
            /** Rows in the file (when done). */
            'row_count' => $this->row_count,
            /** Why it failed: forbidden | invalid_filters | row_limit_exceeded | internal. */
            'error_code' => $this->error_code,
            'created_at' => $this->created_at->toIso8601String(),
            'finished_at' => $this->finished_at?->toIso8601String(),
            'expires_at' => $this->expires_at?->toIso8601String(),
        ];
    }
}
