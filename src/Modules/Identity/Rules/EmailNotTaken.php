<?php

declare(strict_types=1);

namespace Modules\Identity\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\DB;

/**
 * G-24: an email is free only when no other account and no other employee record (deleted ones included) uses it in
 * ANY letter case: `CEO@x` and `ceo@x` are the same login. Gives a 422 before the lower(email) unique indexes would.
 */
final readonly class EmailNotTaken implements ValidationRule
{
    public function __construct(private ?string $ignoreUserId = null, private ?string $ignoreEmployeeId = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || trim($value) === '') {
            return;
        }

        $email = mb_strtolower(trim($value));
        $taken = DB::table('users')->whereRaw('lower(email) = ?', [$email])
            ->when($this->ignoreUserId !== null, fn ($q) => $q->where('id', '!=', $this->ignoreUserId))->exists()
            || DB::table('employees')->whereRaw('lower(email) = ?', [$email])
                ->when($this->ignoreEmployeeId !== null, fn ($q) => $q->where('id', '!=', $this->ignoreEmployeeId))->exists();

        if ($taken) {
            $fail(__('validation.unique', ['attribute' => $attribute]));
        }
    }
}
