<?php

declare(strict_types=1);

namespace Modules\Complaints\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Enums\ComplaintStatus;
use Modules\Shared\Http\Requests\Concerns\HasPagination;

final class ListComplaintsRequest extends FormRequest
{
    use HasPagination;

    /** Everyone may ask; the list only ever contains what ComplaintVisibility allows. */
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            /** mine = complaints I filed; handling = complaints I handle; all (default) = both. */
            'scope' => ['sometimes', Rule::in(['all', 'mine', 'handling'])],
            'status' => ['sometimes', Rule::enum(ComplaintStatus::class)],
            'level' => ['sometimes', Rule::enum(ComplaintLevel::class)],
            /** 1 = only open complaints past their deadline. */
            'overdue' => ['sometimes', 'boolean'],
            ...$this->paginationRules(),
        ];
    }

    public function scope(): string
    {
        return $this->filled('scope') ? $this->string('scope')->toString() : 'all';
    }
}
