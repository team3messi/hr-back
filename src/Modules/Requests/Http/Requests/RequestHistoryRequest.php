<?php

declare(strict_types=1);

namespace Modules\Requests\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Requests\Enums\RequestHistoryType;
use Modules\Requests\Rules\KeysetCursor;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * An employee's request history. Authorized BEFORE validation: the employee, their current managers (subtree), or an
 * org-wide viewer holding any per-type permission (requests.view_all, leave.view_all, store.view_all,
 * attendance.view_all, memos.view_all, fault_reports.manage), who then sees only those types. Anyone else (and an
 * unknown employee) gets 404.
 */
final class RequestHistoryRequest extends FormRequest
{
    private ?Employee $resolved = null;

    public function authorize(): bool
    {
        $user = $this->user();
        $employee = $this->employee();

        $allowed = $user instanceof User && $user->is_active && (
            $user->employee_id === $employee->id
            || $this->hasAnyTypePermission($user)
            || ($user->employee?->isManagerOf($employee) ?? false)
        );

        if (! $allowed) {
            throw new NotFoundHttpException;
        }

        return true;
    }

    /** Org-wide viewers: any per-type view-all permission (they then see only their types). */
    private function hasAnyTypePermission(User $user): bool
    {
        foreach ([Permission::RequestsViewAll, Permission::LeaveViewAll, Permission::StoreViewAll, Permission::AttendanceViewAll, Permission::MemosViewAll, Permission::FaultReportsManage] as $permission) {
            if ($user->can($permission->value)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** leave | hourly_leave | administrative_need | item_request | fingerprint_correction | memo | fault_report */
            'type' => ['sometimes', 'array'],
            'type.*' => [Rule::enum(RequestHistoryType::class)],
            /** The request's own status (e.g. pending, approved, rejected, cancelled, converted, handed_over, resolved). */
            'status' => ['sometimes', 'string', 'max:32'],
            /** Submitted on or after (Y-m-d). */
            'from' => ['sometimes', 'date_format:Y-m-d'],
            /** Submitted on or before (Y-m-d). */
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            /** The opaque meta.next_cursor of the previous page. */
            'cursor' => ['sometimes', 'string', 'max:1024', new KeysetCursor],
        ];
    }

    public function employee(): Employee
    {
        if ($this->resolved instanceof Employee) {
            return $this->resolved;
        }

        $id = $this->route('employee');
        $employee = is_string($id) ? Employee::query()->withTrashed()->find($id) : null;

        return $this->resolved = $employee ?? throw new NotFoundHttpException;
    }

    /** @return list<RequestHistoryType> */
    public function types(): array
    {
        return array_values(array_filter(array_map(
            fn ($value) => is_string($value) ? RequestHistoryType::tryFrom($value) : null,
            $this->array('type'),
        )));
    }

    public function statusFilter(): ?string
    {
        return $this->filled('status') ? $this->string('status')->toString() : null;
    }

    public function fromDate(): ?CarbonImmutable
    {
        return $this->filled('from') ? CarbonImmutable::parse($this->string('from')->toString()) : null;
    }

    public function toDate(): ?CarbonImmutable
    {
        return $this->filled('to') ? CarbonImmutable::parse($this->string('to')->toString()) : null;
    }
}
