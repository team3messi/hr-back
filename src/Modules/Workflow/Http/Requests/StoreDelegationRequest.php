<?php

declare(strict_types=1);

namespace Modules\Workflow\Http\Requests;

use Carbon\CarbonInterface;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use LogicException;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Employee;
use Modules\Workflow\Models\Delegation;

final class StoreDelegationRequest extends FormRequest
{
    /** Authorization runs before validation; the delegator defaults to the user's own employee record. */
    public function authorize(): bool
    {
        $delegator = $this->delegator();

        return $delegator !== null && Gate::allows('create', [Delegation::class, $delegator]);
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            /** The manager who delegates. Default: me. Another manager requires `delegations.manage` (HR). */
            'delegator_employee_id' => ['sometimes', 'uuid'],
            /** Any active employee except the delegator. */
            'delegate_employee_id' => [
                'required', 'bail', 'uuid',
                Rule::exists('employees', 'id')->where('status', EmployeeStatus::Active->value)->whereNull('deleted_at'),
                Rule::notIn([$this->delegator()?->id]),
            ],
            /** From today on (Y-m-d). */
            'starts_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }

    public function delegator(): ?Employee
    {
        $id = $this->filled('delegator_employee_id') ? $this->input('delegator_employee_id') : $this->user()?->employee_id;

        return is_string($id) && Str::isUuid($id) ? Employee::query()->find($id) : null;
    }

    public function delegate(): Employee
    {
        return Employee::query()->findOrFail($this->string('delegate_employee_id')->toString());
    }

    public function startsOn(): CarbonInterface
    {
        return $this->date('starts_on', 'Y-m-d') ?? throw new LogicException('starts_on is validated as required.');
    }

    public function endsOn(): CarbonInterface
    {
        return $this->date('ends_on', 'Y-m-d') ?? throw new LogicException('ends_on is validated as required.');
    }
}
