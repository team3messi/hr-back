<?php

declare(strict_types=1);

namespace Modules\Complaints\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Shared\Http\Requests\Concerns\HasPagination;

final class ListComplaintDelegationsRequest extends FormRequest
{
    use HasPagination;

    /** Everyone may ask; only delegations where they are the delegator or delegate are returned. */
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return $this->paginationRules();
    }
}
