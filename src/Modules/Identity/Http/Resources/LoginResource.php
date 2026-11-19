<?php

declare(strict_types=1);

namespace Modules\Identity\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Identity\Models\User;

/**
 * @property array{user: User, token: string} $resource
 */
final class LoginResource extends JsonResource
{
    /** @return array{token: string, token_type: string, user: AuthUserResource} */
    public function toArray(Request $request): array
    {
        return [
            /** Send as `Authorization: Bearer <token>`. Expires after 30 days without use. */
            'token' => $this->resource['token'],
            'token_type' => 'Bearer',
            'user' => new AuthUserResource($this->resource['user']),
        ];
    }
}
