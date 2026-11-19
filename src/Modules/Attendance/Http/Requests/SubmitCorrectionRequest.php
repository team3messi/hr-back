<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Modules\Attendance\Models\FingerprintCorrection;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;

/**
 * Submit a fingerprint correction for myself, or (a manager) on behalf of an employee in my subtree. Authorized
 * before validation; an unknown or malformed employee_id answers 403 without revealing which ids exist.
 */
final class SubmitCorrectionRequest extends FormRequest
{
    private ?Employee $resolvedEmployee = null;

    public function authorize(): bool
    {
        $employee = $this->targetEmployee();

        return $employee instanceof Employee && Gate::allows('createFor', [FingerprintCorrection::class, $employee]);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** On behalf of this employee (a manager with rights over them, D4). Default: myself. */
            'employee_id' => ['sometimes', 'uuid'],
            /** Y-m-d: the attendance day to correct (a scheduled working day, within 3 working days). */
            'date' => ['required', 'date_format:Y-m-d'],
            /** HH:MM check-in to add / fix. At least one of requested_in and requested_out. */
            'requested_in' => ['nullable', 'required_without:requested_out', 'date_format:H:i'],
            /** HH:MM check-out to add / fix. */
            'requested_out' => ['nullable', 'required_without:requested_in', 'date_format:H:i'],
            /** The check-out is on the next calendar day (night shift only). */
            'requested_out_next_day' => ['sometimes', 'boolean'],
            'reason' => ['required', 'string', 'max:2000'],
        ];
    }

    public function targetEmployee(): ?Employee
    {
        if ($this->resolvedEmployee instanceof Employee) {
            return $this->resolvedEmployee;
        }

        $user = $this->user();
        $id = $this->input('employee_id');

        if ($id === null || $id === '') {
            $this->resolvedEmployee = $user instanceof User ? $user->employee : null;
        } else {
            $this->resolvedEmployee = is_string($id) && Str::isUuid($id) ? Employee::query()->find($id) : null;
        }

        return $this->resolvedEmployee;
    }

    public function correctionDate(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->string('date')->toString());
    }

    public function requestedIn(): ?string
    {
        return $this->filled('requested_in') ? $this->string('requested_in')->toString() : null;
    }

    public function requestedOut(): ?string
    {
        return $this->filled('requested_out') ? $this->string('requested_out')->toString() : null;
    }

    public function outNextDay(): bool
    {
        return $this->boolean('requested_out_next_day');
    }

    public function reason(): string
    {
        return $this->string('reason')->toString();
    }
}
