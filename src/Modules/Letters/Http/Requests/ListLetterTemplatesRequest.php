<?php

declare(strict_types=1);

namespace Modules\Letters\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Identity\Enums\Permission;
use Modules\Letters\Enums\LetterKind;
use Modules\Shared\Http\Requests\Concerns\HasPagination;

/** Letter templates: letters.templates.manage (hr). */
final class ListLetterTemplatesRequest extends FormRequest
{
    use HasPagination;

    public function authorize(): bool
    {
        return $this->user()?->can(Permission::LetterTemplatesManage->value) ?? false;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            ...$this->paginationRules(),
            'kind' => ['sometimes', Rule::enum(LetterKind::class)],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function kind(): ?LetterKind
    {
        return $this->filled('kind') ? $this->enum('kind', LetterKind::class) : null;
    }

    public function active(): ?bool
    {
        return $this->has('is_active') ? $this->boolean('is_active') : null;
    }
}
