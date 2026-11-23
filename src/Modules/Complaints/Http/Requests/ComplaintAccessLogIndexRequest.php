<?php

declare(strict_types=1);

namespace Modules\Complaints\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Complaints\Enums\ComplaintAccessAction;
use Modules\Identity\Enums\Role;
use Modules\Shared\Http\Requests\Concerns\HasPagination;

/** The Deputy CEO's oversight list of complaint access entries (metadata only, V15). deputy_ceo role only. */
final class ComplaintAccessLogIndexRequest extends FormRequest
{
    use HasPagination;

    public function authorize(): bool
    {
        return $this->user()?->hasRole(Role::DeputyCeo->value) ?? false;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            ...$this->paginationRules(),
            /**
             * Only this complaint's entries, by its opaque `complaint_ref` from an earlier listing (never a complaint
             * id: an unknown and a real reference answer the same way, so nothing is confirmed).
             */
            'complaint_ref' => ['sometimes', 'string', 'max:64'],
            /** Y-m-d: entries on or after this day. */
            'from' => ['sometimes', 'date_format:Y-m-d'],
            /** Y-m-d: entries on or before this day (inclusive). */
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            /**
             * The action as shown in this list: `viewed` / `updated` for complaints you don't handle, the real action for
             * those you handle and for delegation entries. There is no filter by person (V23).
             */
            'action' => ['sometimes', 'string', Rule::in(self::actions())],
        ];
    }

    /** @return list<string> every action value this list can show */
    public static function actions(): array
    {
        return array_values(array_unique([...array_map(fn (ComplaintAccessAction $a): string => $a->value, ComplaintAccessAction::cases()), 'updated']));
    }

    public function day(string $key): ?CarbonImmutable
    {
        $value = $this->filter($key);

        return $value === null ? null : CarbonImmutable::createFromFormat('Y-m-d', $value)?->startOfDay();
    }

    public function filter(string $key): ?string
    {
        return $this->filled($key) ? $this->string($key)->toString() : null;
    }
}
