<?php

declare(strict_types=1);

namespace Modules\Identity\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Identity\Services\RoleGrantGuard;
use Modules\Shared\Http\Requests\Concerns\HasPagination;

/** Used by GET roles and GET permissions (roles.manage). */
final class ListRolesRequest extends FormRequest
{
    use HasPagination;

    public function authorize(): bool
    {
        $user = $this->user();

        // The system admin, or an active CEO (who edits the sensitive permissions, V8).
        return $user instanceof User && ($user->can(Permission::RolesManage->value) || RoleGrantGuard::isActiveCeo($user));
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return $this->paginationRules();
    }
}
