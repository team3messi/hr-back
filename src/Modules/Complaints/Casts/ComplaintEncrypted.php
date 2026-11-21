<?php

declare(strict_types=1);

namespace Modules\Complaints\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Modules\Complaints\Services\ComplaintCrypt;

/**
 * H-22: like Laravel's `encrypted` cast, but with the dedicated complaints key (ComplaintCrypt), never APP_KEY.
 *
 * @implements CastsAttributes<string|null, string|null>
 */
final class ComplaintEncrypted implements CastsAttributes
{
    /** @param  array<string, mixed>  $attributes */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return is_string($value) ? app(ComplaintCrypt::class)->decryptString($value) : null;
    }

    /** @param  array<string, mixed>  $attributes */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : app(ComplaintCrypt::class)->encryptString($value);
    }
}
