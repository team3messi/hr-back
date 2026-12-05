<?php

declare(strict_types=1);

namespace Modules\Employees\Enums;

use Illuminate\Contracts\Database\Eloquent\Castable;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use JsonSerializable;
use Modules\Employees\Models\EmploymentTypeRecord;
use Stringable;
use ValueError;

/**
 * Also used as the contract type (agreed: contract type = employment type).
 *
 * V52: no longer a fixed PHP enum: the types are the rows of `employment_types`, which HR edits in the settings. This
 * value carries one type's code and keeps the former enum's surface (`->value`, from / tryFrom / cases). One
 * instance per code, so `===` still compares types.
 */
final class EmploymentType implements Castable, JsonSerializable, Stringable
{
    /** @var array<string, self> */
    private static array $instances = [];

    private function __construct(public readonly string $value) {}

    /** The value of a stored code, without looking it up. */
    public static function of(string $code): self
    {
        return self::$instances[$code] ??= new self($code);
    }

    public static function permanent(): self
    {
        return self::of('permanent');
    }

    public static function fixedTerm(): self
    {
        return self::of('fixed_term');
    }

    public static function partTime(): self
    {
        return self::of('part_time');
    }

    public static function trainee(): self
    {
        return self::of('trainee');
    }

    /** A type of the list by its code or by its Arabic / English name (imports); null when unknown. */
    public static function tryFrom(string $text): ?self
    {
        if ($text === '') {
            return null;
        }

        $lower = mb_strtolower($text);
        $code = EmploymentTypeRecord::query()->where('code', $lower)->value('code')
            ?? EmploymentTypeRecord::query()->whereRaw('lower(name_ar) = ? or lower(name_en) = ?', [$lower, $lower])->value('code');

        return is_string($code) ? self::of($code) : null;
    }

    public static function from(string $text): self
    {
        return self::tryFrom($text) ?? throw new ValueError("Unknown employment type: {$text}");
    }

    /** @return list<self> every type of the list (inactive ones too), in the list's order */
    public static function cases(): array
    {
        return array_values(EmploymentTypeRecord::query()->orderBy('position')->orderBy('created_at')->pluck('code')
            ->map(fn (mixed $code): self => self::of((string) $code))->all());
    }

    public function record(): ?EmploymentTypeRecord
    {
        return EmploymentTypeRecord::query()->where('code', $this->value)->first();
    }

    /** Contracts of these types must have an end date. */
    public function requiresEndDate(): bool
    {
        $record = $this->record();

        return $record !== null && $record->requires_end_date;
    }

    public function label(?string $locale = null): string
    {
        return $this->record()?->name($locale) ?? $this->value;
    }

    public function jsonSerialize(): string
    {
        return $this->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }

    /**
     * @param  array<array-key, mixed>  $arguments
     * @return CastsAttributes<self, self|string>
     */
    public static function castUsing(array $arguments): CastsAttributes
    {
        return new class implements CastsAttributes
        {
            public function get(Model $model, string $key, mixed $value, array $attributes): ?EmploymentType
            {
                return is_string($value) ? EmploymentType::of($value) : null;
            }

            public function set(Model $model, string $key, mixed $value, array $attributes): ?string
            {
                if ($value instanceof EmploymentType) {
                    return $value->value;
                }

                return is_string($value) ? $value : null;
            }
        };
    }
}
