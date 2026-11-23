<?php

declare(strict_types=1);

namespace Modules\Employees\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Modules\Employees\Models\Employee;

final class UploadEmployeePhotoRequest extends FormRequest
{
    /** Authorization runs BEFORE validation, so unauthorized users learn nothing from uniqueness errors. */
    public function authorize(): bool
    {
        return $this->route('employee') instanceof Employee && Gate::allows('update', $this->route('employee'));
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** JPG or PNG (the content must be a real image), max 2 MB (P11). Replaces the current photo. */
            'photo' => ['required', 'file', 'mimes:jpg,jpeg,png', 'max:2048', 'dimensions:min_width=1,min_height=1'],
        ];
    }
}
