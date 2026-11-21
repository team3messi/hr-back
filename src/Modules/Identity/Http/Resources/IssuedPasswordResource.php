<?php

declare(strict_types=1);

namespace Modules\Identity\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Identity\Models\User;

/**
 * An account together with its newly generated temporary password.
 *
 * @property array{user: User, temporary_password: string|null, sent: bool} $resource
 */
final class IssuedPasswordResource extends JsonResource
{
    /** @return array{user: UserResource, temporary_password: string|null} */
    public function toArray(Request $request): array
    {
        return [
            'user' => new UserResource($this->resource['user']),
            /** Shown ONCE: it is never stored readable and cannot be retrieved again. */
            'temporary_password' => $this->resource['temporary_password'],
        ];
    }
}
