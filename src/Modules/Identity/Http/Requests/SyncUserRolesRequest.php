<?php

declare(strict_types=1);

namespace Modules\Identity\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;

final class SyncUserRolesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('assignRoles', User::class) ?? false;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            /** The complete new list of role names (replaces the current roles). */
            'roles' => ['present', 'array'],
            'roles.*' => ['required', 'string', 'distinct', Rule::enum(Role::class)],
        ];
    }

    /** @return list<string> */
    public function roles(): array
    {
        /** @var list<string> $roles */
        $roles = array_values($this->validated('roles'));

        return $roles;
    }
}
