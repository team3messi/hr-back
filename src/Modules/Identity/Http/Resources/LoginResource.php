<?php

declare(strict_types=1);

namespace Modules\Identity\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Identity\Models\User;

/**
 * Body of login and refresh. The refresh token itself is never in the body: it is set as the
 * HttpOnly `hr_refresh_token` cookie.
 *
 * @property array{user: User, token: string, expires_in: int, refresh_token: string} $resource
 */
final class LoginResource extends JsonResource
{
    /** @return array{token: string, token_type: string, expires_in: int, user: AuthUserResource} */
    public function toArray(Request $request): array
    {
        return [
            /** Access token. Send as `Authorization: Bearer <token>`. Short-lived: call `POST auth/refresh` before it expires. */
            'token' => $this->resource['token'],
            'token_type' => 'Bearer',
            /**
             * Seconds until the access token expires (900 = 15 minutes).
             *
             * @var int
             */
            'expires_in' => $this->resource['expires_in'],
            'user' => new AuthUserResource($this->resource['user']),
        ];
    }
}
