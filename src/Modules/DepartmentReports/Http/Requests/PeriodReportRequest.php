<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Http\Requests;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;

/**
 * V57: one employee (`employee_id`) OR one team (`department_id`, with its subtree), `from`–`to` (at most 366 days).
 * Readers: `department_reports.view_all` (any employee or team) and department managers (their departments' subtree).
 * An employee or team outside the reader's scope is refused like an unknown id.
 */
final class PeriodReportRequest extends FormRequest
{
    public const int MAX_DAYS = 366;

    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && ($this->seesAll($user) || $this->managedIds($user) !== []);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'employee_id' => ['required_without:department_id', 'prohibits:department_id', 'uuid', $this->inScope('employee')],
            'department_id' => ['required_without:employee_id', 'uuid', $this->inScope('department')],
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from', function (string $attribute, mixed $value, Closure $fail): void {
                $from = $this->input('from');

                if (is_string($from) && is_string($value) && strtotime($from) !== false && strtotime($value) !== false
                    && CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($value)) + 1 > self::MAX_DAYS) {
                    $fail(__('department_reports.period_too_long', ['days' => self::MAX_DAYS]));
                }
            }],
        ];
    }

    public function subject(): Employee|Department
    {
        if ($this->filled('employee_id')) {
            return Employee::query()->findOrFail($this->string('employee_id')->toString());
        }

        return Department::query()->findOrFail($this->string('department_id')->toString());
    }

    public function from(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->string('from')->toString())->startOfDay();
    }

    public function to(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->string('to')->toString())->startOfDay();
    }

    private function inScope(string $kind): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($kind): void {
            $user = $this->user();

            if (! is_string($value) || ! $user instanceof User) {
                return;
            }

            $department = $kind === 'employee'
                ? Employee::query()->whereKey($value)->value('department_id')
                : (Department::query()->whereKey($value)->exists() ? $value : null);
            $exists = $kind === 'employee' ? Employee::query()->whereKey($value)->exists() : $department !== null;
            $visible = $exists && ($this->seesAll($user) || in_array($department, $this->managedIds($user), true));

            if (! $visible) {
                $fail(__('validation.exists', ['attribute' => __('validation.attributes.'.$attribute)]));
            }
        };
    }

    private function seesAll(User $user): bool
    {
        return $user->can(Permission::DepartmentReportsViewAll->value);
    }

    /** @return list<string> */
    private function managedIds(User $user): array
    {
        return $user->employee?->managedDepartmentSubtreeIds() ?? [];
    }
}
