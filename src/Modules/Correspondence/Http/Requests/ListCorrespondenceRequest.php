<?php

declare(strict_types=1);

namespace Modules\Correspondence\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Correspondence\Enums\CorrespondenceDirection;
use Modules\Correspondence\Enums\CorrespondenceStatus;
use Modules\Identity\Models\User;

/** The register: every signed-in account; only the letters the viewer may see (CO2, C4). */
final class ListCorrespondenceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() instanceof User;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'direction' => ['sometimes', Rule::enum(CorrespondenceDirection::class)],
            'status' => ['sometimes', Rule::enum(CorrespondenceStatus::class)],
            /** `me`: only the letters assigned to you. */
            'assigned' => ['sometimes', Rule::in(['me'])],
            /** Number, subject, counterparty, external reference or summary. */
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            /** The registration year (the number's year). */
            'year' => ['sometimes', 'integer', 'min:2000', 'max:2100'],
            /** 1: past the due date and not closed. */
            'overdue' => ['sometimes', 'boolean'],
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

    /** @return array{direction: ?CorrespondenceDirection, status: ?CorrespondenceStatus, assigned_to_me: bool, q: ?string, year: ?int, overdue: bool} */
    public function filters(): array
    {
        return [
            'direction' => $this->filled('direction') ? CorrespondenceDirection::from($this->string('direction')->toString()) : null,
            'status' => $this->filled('status') ? CorrespondenceStatus::from($this->string('status')->toString()) : null,
            'assigned_to_me' => $this->input('assigned') === 'me',
            'q' => $this->filled('q') ? $this->string('q')->trim()->toString() : null,
            'year' => $this->filled('year') ? $this->integer('year') : null,
            'overdue' => $this->boolean('overdue'),
        ];
    }

    public function perPage(): int
    {
        return $this->integer('per_page', 15);
    }
}
