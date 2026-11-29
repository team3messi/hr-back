<?php

declare(strict_types=1);

namespace Modules\Shared\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/** Any signed-in, usable account may report the page it opened (the route's middleware already checked that). */
final class RecordPageViewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** The page's path in the app, e.g. `/employees/0195…` (query string and fragment are dropped). */
            'path' => ['required', 'string', 'max:500', 'regex:#^/[^\s]*$#u'],
        ];
    }

    public function path(): string
    {
        return $this->string('path')->toString();
    }
}
