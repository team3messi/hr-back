<?php

declare(strict_types=1);

namespace Modules\Employees\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Modules\Employees\Models\EmploymentTypeRecord;

/**
 * V52: a code of the employment types list. Filters take any type; new values (`activeOnly`) only active ones, except
 * the record's own current type, which may be sent back unchanged.
 */
final readonly class KnownEmploymentType implements ValidationRule
{
    public function __construct(private bool $activeOnly = false, private ?string $current = null) {}

    public static function assignable(?string $current = null): self
    {
        return new self(true, $current);
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $type = is_string($value) ? EmploymentTypeRecord::query()->where('code', $value)->first() : null;

        if (! $type instanceof EmploymentTypeRecord || ($this->activeOnly && ! $type->is_active && $value !== $this->current)) {
            $fail(__('validation.enum'));
        }
    }
}
