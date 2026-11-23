<?php

declare(strict_types=1);

namespace Modules\Requests\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\Requests\Enums\AdministrativeNeedStatus;
use Modules\Requests\Models\AdministrativeNeed;

final class ListAdministrativeNeedsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('viewAny', AdministrativeNeed::class);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
            /** pending | completed | rejected | cancelled */
            'status' => ['sometimes', Rule::enum(AdministrativeNeedStatus::class)],
            /** Requester (within what the user may see). */
            'employee_id' => ['sometimes', 'uuid'],
            /** 1 = only my own needs. */
            'mine' => ['sometimes', 'boolean'],
            /** Title, description, or the requester's name / employee number (case-insensitive; narrows only). */
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            /** Submitted on or after this day (Y-m-d). */
            'from' => ['sometimes', 'date_format:Y-m-d'],
            /** Submitted on or before this day (Y-m-d). */
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
        ];
    }

    public function perPage(): int
    {
        return $this->integer('per_page', 15);
    }

    public function status(): ?AdministrativeNeedStatus
    {
        return $this->enum('status', AdministrativeNeedStatus::class);
    }

    public function employeeId(): ?string
    {
        return $this->has('employee_id') ? $this->string('employee_id')->toString() : null;
    }

    /** @return array{search: ?string, from: ?CarbonImmutable, to: ?CarbonImmutable} */
    public function filters(): array
    {
        return [
            'search' => $this->filled('search') ? $this->string('search')->trim()->toString() : null,
            'from' => $this->filled('from') ? CarbonImmutable::parse($this->string('from')->toString()) : null,
            'to' => $this->filled('to') ? CarbonImmutable::parse($this->string('to')->toString()) : null,
        ];
    }

    public function mineOnly(): bool
    {
        return $this->boolean('mine');
    }
}
