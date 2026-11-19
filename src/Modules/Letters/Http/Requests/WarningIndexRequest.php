<?php

declare(strict_types=1);

namespace Modules\Letters\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Letters\Enums\WarningStatus;
use Modules\Requests\Services\AttachmentStore;
use Modules\Shared\Http\Requests\Concerns\HasPagination;
use RuntimeException;

/**
 * GET warnings (any logged-in user; scoped by ListWarnings) or POST a case: HR (warnings.manage), or a department
 * manager for an employee of their subtree (403 otherwise, before validation).
 */
final class WarningIndexRequest extends FormRequest
{
    use HasPagination;

    public function authorize(): bool
    {
        $user = $this->user();

        if (! $user instanceof User) {
            return false;
        }

        if (! $this->isMethod('POST')) {
            return true;
        }

        if ($user->can(Permission::WarningsManage->value)) {
            return true;
        }

        // A manager may only recommend for an employee of their subtree: checked here, before validation, so nothing
        // (not even whether an id exists) is revealed about other employees.
        $manager = $user->employee;
        $employeeId = $this->input('employee_id');
        $employee = is_string($employeeId) && Str::isUuid($employeeId) ? Employee::query()->find($employeeId) : null;

        return $manager instanceof Employee && $employee instanceof Employee && $manager->isManagerOf($employee);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        if ($this->isMethod('POST')) {
            return [
                'employee_id' => ['required', 'uuid', Rule::exists('employees', 'id')->withoutTrashed()],
                'incident_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
                'description' => ['required', 'string', 'max:10000'],
                /** Up to 5 evidence files (PDF/JPG/PNG, 10 MB each); HR and Administration only. */
                'attachments' => ['sometimes', 'array', 'max:5'],
                'attachments.*' => ['required', ...AttachmentStore::rules()],
            ];
        }

        return [
            ...$this->paginationRules(),
            'employee_id' => ['sometimes', 'uuid'],
            'status' => ['sometimes', Rule::enum(WarningStatus::class)],
        ];
    }

    public function viewer(): User
    {
        $user = $this->user();

        return $user instanceof User ? $user : throw new RuntimeException('Authorized without a user.');
    }

    public function filter(string $key): ?string
    {
        return $this->filled($key) ? $this->string($key)->toString() : null;
    }

    /** @return list<UploadedFile> */
    public function evidence(): array
    {
        $files = $this->file('attachments');

        return is_array($files) ? array_values($files) : [];
    }
}
