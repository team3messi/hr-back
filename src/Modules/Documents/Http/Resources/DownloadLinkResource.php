<?php

declare(strict_types=1);

namespace Modules\Documents\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A short-lived signed file URL.
 *
 * @property array{url: string, expires_at: string} $resource
 */
final class DownloadLinkResource extends JsonResource
{
    /** @return array{url: string, expires_at: string} */
    public function toArray(Request $request): array
    {
        return [
            /** Temporary signed URL; no auth header needed. */
            'url' => $this->resource['url'],
            /** ISO 8601; the URL stops working after this time (5 minutes). */
            'expires_at' => $this->resource['expires_at'],
        ];
    }
}
