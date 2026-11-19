<?php

declare(strict_types=1);

namespace Modules\Identity\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;

final class CreateUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', User::class) ?? false;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            /** Must not be used by another account or by any employee (an employee's account always takes their email). */
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email'), Rule::unique('employees', 'email')],
            /** Role names. `employee` is not allowed: this account has no employee record. */
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['required', 'string', 'distinct', Rule::enum(Role::class)->except([Role::Employee])],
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
