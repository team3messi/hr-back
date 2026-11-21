<?php

declare(strict_types=1);

namespace Modules\Identity\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Identity\Services\RoleGrantGuard;

final class SyncRolePermissionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        // V8: the system admin (ordinary permissions) or an active CEO (also sensitive ones; checked by the action).
        return $user instanceof User && ($user->can(Permission::RolesManage->value) || RoleGrantGuard::isActiveCeo($user));
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            /** The complete new list of permission names (replaces the current ones). */
            'permissions' => ['present', 'array'],
            'permissions.*' => ['required', 'string', 'distinct', Rule::enum(Permission::class)],
        ];
    }

    /** @return list<string> */
    public function permissions(): array
    {
        /** @var list<string> $permissions */
        $permissions = array_values($this->validated('permissions'));

        return $permissions;
    }
}
