<?php

declare(strict_types=1);

namespace Modules\Complaints\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Modules\Identity\Enums\Role;
use Modules\Shared\Http\Requests\Concerns\HasPagination;

/** B1-4: the oversight summary, for the same audience as the oversight list: deputy_ceo role only. */
final class ComplaintAccessLogSummaryRequest extends FormRequest
{
    use HasPagination;

    public function authorize(): bool
    {
        return $this->user()?->hasRole(Role::DeputyCeo->value) ?? false;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [...$this->paginationRules(), 'page' => ['sometimes', 'integer', 'min:1']];
    }

    public function page(): int
    {
        return $this->integer('page', 1);
    }
}
