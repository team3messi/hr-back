<?php

declare(strict_types=1);

namespace Modules\Complaints\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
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
        ];
    }

    public function filter(string $key): ?string
    {
        return $this->filled($key) ? $this->string($key)->toString() : null;
    }
}
