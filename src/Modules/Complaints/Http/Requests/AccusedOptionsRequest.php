<?php

declare(strict_types=1);

namespace Modules\Complaints\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class AccusedOptionsRequest extends FormRequest
{
    /** Only employees file complaints, so only they use the picker. */
    public function authorize(): bool
    {
        return $this->user()?->employee_id !== null;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            /** Part of a name, employee number, department name or code. */
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
        ];
    }
}
