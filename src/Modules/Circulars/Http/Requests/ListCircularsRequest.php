<?php

declare(strict_types=1);

namespace Modules\Circulars\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ListCircularsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** received (default) | sent | all (circulars.view_all) */
            'box' => ['sometimes', Rule::in(['received', 'sent', 'all'])],
            /** 1 = received circulars still waiting for my acknowledgment. */
            'pending_acknowledgment' => ['sometimes', 'boolean'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    public function box(): string
    {
        return $this->string('box', 'received')->toString();
    }

    public function pendingOnly(): bool
    {
        return $this->boolean('pending_acknowledgment');
    }

    public function perPage(): int
    {
        return $this->integer('per_page', 15);
    }
}
