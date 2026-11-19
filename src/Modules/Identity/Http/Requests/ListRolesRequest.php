<?php

declare(strict_types=1);

namespace Modules\Identity\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Identity\Enums\Permission;
use Modules\Shared\Http\Requests\Concerns\HasPagination;

/** Used by GET roles and GET permissions (roles.manage). */
final class ListRolesRequest extends FormRequest
{
    use HasPagination;

    public function authorize(): bool
    {
        return $this->user()?->can(Permission::RolesManage->value) ?? false;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return $this->paginationRules();
    }
}
