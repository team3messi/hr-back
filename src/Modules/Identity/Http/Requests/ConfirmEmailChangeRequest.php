<?php

declare(strict_types=1);

namespace Modules\Identity\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/** Public (the token is the proof): the link the NEW address received. */
final class ConfirmEmailChangeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** The `token` query parameter of the emailed link. */
            'token' => ['required', 'string', 'size:64'],
        ];
    }
}
