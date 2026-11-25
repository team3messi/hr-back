<?php

declare(strict_types=1);

namespace Modules\Workflow\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Shared\Http\Requests\Concerns\HasPagination;
use Modules\Workflow\Http\Requests\Concerns\FiltersRequestTypes;

/** Department heads (their managed subtree) and `requests.view_all`; everyone else 403 (before validation). */
final class ListPendingApprovalsRequest extends FormRequest
{
    use FiltersRequestTypes;
    use HasPagination;

    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && $user->is_active
            && ($user->can(Permission::RequestsViewAll->value) || ($user->employee?->managedDepartmentSubtreeIds() ?? []) !== []);
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            /** 1: only steps past their deadline (escalate_at before now; a step without a deadline is never overdue). */
            'overdue' => ['sometimes', 'boolean'],
            ...$this->requestTypeRules(),
            ...$this->paginationRules(),
        ];
    }

    public function overdueOnly(): bool
    {
        return $this->boolean('overdue');
    }
}
