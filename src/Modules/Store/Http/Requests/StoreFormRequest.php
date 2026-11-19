<?php

declare(strict_types=1);

namespace Modules\Store\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;

/** Shared helpers: a permission check for authorize(), the decimal quantity rule and optional strings. */
abstract class StoreFormRequest extends FormRequest
{
    /** Decimal quantity as sent (string or number): up to 9 digits and 3 decimals. Unit rules are checked later. */
    public const string QUANTITY = 'regex:/^\d{1,9}(\.\d{1,3})?$/';

    protected function userCan(Permission $permission): bool
    {
        $user = $this->user();

        return $user instanceof User && $user->can($permission->value);
    }

    public function optional(string $key): ?string
    {
        return $this->filled($key) ? $this->string($key)->toString() : null;
    }

    /** @return list<string> */
    public function strings(string $key): array
    {
        return array_values(array_filter(array_map(fn (mixed $v): ?string => is_scalar($v) ? (string) $v : null, $this->array($key)), fn (?string $v): bool => $v !== null));
    }
}
