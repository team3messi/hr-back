<?php

declare(strict_types=1);

namespace Modules\Workflow\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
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
            ...$this->paginationRules(),
        ];
    }

    public function requestType(): ?RequestType
    {
        return $this->filled('request_type') ? $this->enum('request_type', RequestType::class) : null;
    }
}
