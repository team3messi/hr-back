<?php

declare(strict_types=1);

namespace Modules\Organization\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\Organization\Models\JobTitle;

final class UpdateJobTitleRequest extends FormRequest
{
    /** Authorization runs BEFORE validation, so unauthorized users learn nothing from uniqueness errors. */
    public function authorize(): bool
    {
        return $this->route('jobTitle') instanceof JobTitle && Gate::allows('update', $this->route('jobTitle'));
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $jobTitle = $this->route('jobTitle');
        $ignoreId = $jobTitle instanceof JobTitle ? $jobTitle->id : null;

        return [
            'name_ar' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('job_titles', 'name_ar')->ignore($ignoreId)],
            'name_en' => ['sometimes', 'nullable', 'string', 'max:255'],
            /** Inactive job titles can no longer be given to employees; use this instead of deleting a used title. */
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
