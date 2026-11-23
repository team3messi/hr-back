<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Modules\Identity\Models\User;

/** Rooms: every account; the list holds only the rooms the viewer may open (R11; an employee gets an empty list). */
final class ListRoomsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() instanceof User;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'department_id' => ['sometimes', 'uuid'],
            'general' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            /** Name (Arabic / English) or code. */
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    public function viewer(): User
    {
        $user = $this->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }

    /** @return array{department_id: ?string, general: ?bool, is_active: ?bool, search: ?string} */
    public function filters(): array
    {
        return [
            'department_id' => $this->filled('department_id') ? strtolower($this->string('department_id')->toString()) : null,
            'general' => $this->has('general') ? $this->boolean('general') : null,
            'is_active' => $this->has('is_active') ? $this->boolean('is_active') : null,
            'search' => $this->filled('search') ? $this->string('search')->trim()->toString() : null,
        ];
    }

    public function perPage(): int
    {
        return $this->integer('per_page', 15);
    }
}
