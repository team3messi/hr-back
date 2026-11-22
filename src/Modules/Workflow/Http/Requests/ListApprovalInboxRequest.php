<?php

declare(strict_types=1);

namespace Modules\Workflow\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Identity\Enums\Role;
use Modules\Shared\Http\Requests\Concerns\HasPagination;
use Modules\Workflow\Enums\RequestType;

final class ListApprovalInboxRequest extends FormRequest
{
    use HasPagination;

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            /** Only steps of this request type. */
            'request_type' => ['sometimes', Rule::enum(RequestType::class)],
            /** `person` (steps assigned to you or a manager you stand in for) or `role:<role>` (e.g. `role:hr`: steps assigned to that role). Only narrows your inbox. */
            'approver_kind' => ['sometimes', 'string', Rule::in(['person', ...array_map(fn (Role $role): string => 'role:'.$role->value, Role::cases())])],
            ...$this->paginationRules(),
        ];
    }

    /** @return array{0: 'person'|'role', 1: string|null}|null */
    public function approverKind(): ?array
    {
        if (! $this->filled('approver_kind')) {
            return null;
        }

        $kind = $this->string('approver_kind')->toString();

        return $kind === 'person' ? ['person', null] : ['role', substr($kind, 5)];
    }

    public function requestType(): ?RequestType
    {
        return $this->filled('request_type') ? $this->enum('request_type', RequestType::class) : null;
    }
}
