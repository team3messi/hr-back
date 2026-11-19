<?php

declare(strict_types=1);

namespace Modules\Complaints\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property array{url: string, expires_at: string} $resource
 */
final class ComplaintAttachmentLinkResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            /** Signed, valid for 5 minutes; opening it downloads the decrypted file (no auth header needed). */
            'url' => $this->resource['url'],
            'expires_at' => $this->resource['expires_at'],
        ];
    }
}
