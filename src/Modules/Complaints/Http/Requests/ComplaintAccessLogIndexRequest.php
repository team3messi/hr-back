<?php

declare(strict_types=1);

namespace Modules\Complaints\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Modules\Identity\Enums\Role;
use Modules\Shared\Http\Requests\Concerns\HasPagination;

/** The owner's oversight list of complaint access entries (metadata only). Owner role only. */
final class ComplaintAccessLogIndexRequest extends FormRequest
{
    use HasPagination;

    public function authorize(): bool
    {
        return $this->user()?->hasRole(Role::Owner->value) ?? false;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            ...$this->paginationRules(),
            /** Only this complaint's entries. */
            'complaint_id' => ['sometimes', 'uuid'],
            /** Only this user's entries. */
            'user_id' => ['sometimes', 'uuid'],
        ];
    }

    public function filter(string $key): ?string
    {
        return $this->filled($key) ? $this->string($key)->toString() : null;
    }
}
