<?php

declare(strict_types=1);

namespace Modules\Employees\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Employees\Enums\EmploymentType;
use Modules\Employees\Rules\KnownEmploymentType;
use Modules\Identity\Enums\Permission;

/** F5: the all-contracts list. HR only (`contracts.view_all`), checked before validation. */
final class ListAllContractsRequest extends FormRequest
{
    public const array STATUSES = ['active', 'upcoming', 'ended'];

    public function authorize(): bool
    {
        return $this->user()?->can(Permission::ContractsViewAll->value) ?? false;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        // F6 (M-7): ordering or filtering by salary reveals the values, so only salary viewers (HR) may use them.
        $salaryViewer = $this->user()?->can(Permission::EmployeesViewFinancial->value) ?? false;
        $salaryRule = fn (array $rules): array => $salaryViewer ? ['sometimes', ...$rules] : ['prohibited'];

        return [
            /** active (in force today) | upcoming (starts after today) | ended (ended before today). */
            'status' => ['sometimes', Rule::in(self::STATUSES)],
            /** Only contracts ending before this date (Y-m-d); open-ended contracts are excluded. */
            'ends_before' => ['sometimes', 'date_format:Y-m-d'],
            'employment_type' => ['sometimes', 'string', new KnownEmploymentType],
            /** `salary` / `-salary` (contracts without a salary last). Salary viewers only (F6): 422 otherwise. Default: end date, soonest first, open-ended last. */
            'sort' => $salaryRule([Rule::in(['salary', '-salary'])]),
            /** Salary at least this (IQD). Salary viewers only (F6): 422 otherwise. */
            'salary_min' => $salaryRule(['numeric', 'min:0']),
            /** Salary at most this (IQD). Salary viewers only (F6): 422 otherwise. */
            'salary_max' => $salaryRule(['numeric', 'min:0']),
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    /** @return array{status: ?string, ends_before: ?CarbonImmutable, employment_type: ?EmploymentType, sort: ?string, salary_min: ?string, salary_max: ?string} */
    public function filters(): array
    {
        return [
            'status' => $this->filled('status') ? $this->string('status')->toString() : null,
            'ends_before' => $this->filled('ends_before') ? CarbonImmutable::parse($this->string('ends_before')->toString()) : null,
            'employment_type' => EmploymentType::tryFrom($this->string('employment_type')->toString()),
            'sort' => $this->filled('sort') ? $this->string('sort')->toString() : null,
            'salary_min' => $this->filled('salary_min') ? $this->string('salary_min')->toString() : null,
            'salary_max' => $this->filled('salary_max') ? $this->string('salary_max')->toString() : null,
        ];
    }

    public function perPage(): int
    {
        return $this->integer('per_page', 15);
    }
}
