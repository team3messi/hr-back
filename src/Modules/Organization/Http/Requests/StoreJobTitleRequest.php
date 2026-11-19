<?php

declare(strict_types=1);

namespace Modules\Organization\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\Organization\Models\JobTitle;

final class StoreJobTitleRequest extends FormRequest
{
    /** Authorization runs BEFORE validation, so unauthorized users learn nothing from uniqueness errors. */
    public function authorize(): bool
    {
        return Gate::allows('create', JobTitle::class);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'name_ar' => ['required', 'string', 'max:255', Rule::unique('job_titles', 'name_ar')],
            'name_en' => ['nullable', 'string', 'max:255'],
            /** Defaults to true. */
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
