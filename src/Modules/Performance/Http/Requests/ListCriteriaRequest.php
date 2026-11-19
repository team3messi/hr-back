<?php

declare(strict_types=1);

namespace Modules\Performance\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class ListCriteriaRequest extends FormRequest
{
    /** Any logged-in user (the criteria are not personal data). */
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            /** 1 = include inactive criteria. */
            'include_inactive' => ['sometimes', 'boolean'],
        ];
    }
}
