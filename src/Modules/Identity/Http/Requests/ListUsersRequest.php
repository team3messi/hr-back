<?php

declare(strict_types=1);

namespace Modules\Identity\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Shared\Http\Requests\Concerns\HasPagination;

final class ListUsersRequest extends FormRequest
{
    use HasPagination;

    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', User::class) ?? false;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            /** Searches name, email and employee number (partial, case-insensitive). */
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            /** Only accounts with this role. */
            'role' => ['sometimes', 'string', Rule::enum(Role::class)],
            /** Only active (true) or disabled (false) accounts. */
            'is_active' => ['sometimes', 'boolean'],
            ...$this->paginationRules(),
        ];
    }
}
