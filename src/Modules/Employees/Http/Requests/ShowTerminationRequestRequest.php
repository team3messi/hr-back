<?php

declare(strict_types=1);

namespace Modules\Employees\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Modules\Identity\Models\User;

/** B2-4: any signed-in user may ask; who may see it is answered by the visibility query (404 otherwise, never 403). */
final class ShowTerminationRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() instanceof User;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [];
    }
}
