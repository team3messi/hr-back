<?php

declare(strict_types=1);

namespace Modules\Complaints\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Modules\Identity\Enums\Role;

/** The monthly complaint counts (§13.2-5), for the Deputy CEO since Phase 9 (V4: the auditor views moved there). */
final class ComplaintStatsMonthlyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasRole(Role::DeputyCeo->value) ?? false;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'month' => ['required', 'integer', 'min:1', 'max:12'],
        ];
    }
}
