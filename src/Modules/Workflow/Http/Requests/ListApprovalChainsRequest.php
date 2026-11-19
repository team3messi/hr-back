<?php

declare(strict_types=1);

namespace Modules\Workflow\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Modules\Shared\Http\Requests\Concerns\HasPagination;
use Modules\Workflow\Models\ApprovalChain;

final class ListApprovalChainsRequest extends FormRequest
{
    use HasPagination;

    public function authorize(): bool
    {
        return Gate::allows('viewAny', ApprovalChain::class);
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return $this->paginationRules();
    }
}
