<?php

declare(strict_types=1);

namespace Modules\Employees\Actions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Employee;
use Modules\Employees\Models\EmployeeJobHistory;
use Modules\Employees\Services\AssignmentRules;
use Modules\Identity\Actions\SubmitTwoPersonRequest;
use Modules\Identity\Enums\PasswordResetRequestKind;
use Modules\Identity\Models\PasswordResetRequest;
use Modules\Identity\Models\User;
use Modules\Identity\Services\EmailChange;
use Modules\Identity\Services\RoleGrantGuard;
use Modules\Organization\Services\DepartmentRules;

/**
 * Edits an employee. Only the sent fields change.
 *
 * - Department / job-title / employment-type change of an ACTIVE employee (several at once = one new period): the current job-history period ends the day
 *   before `effective_date` (default today) and a new one starts on it. If `effective_date` equals the
 *   current period's start, the current period is corrected in place.
 * - Before the employee has started (hire date after today), such a change corrects the
 *   first period in place instead.
 * - Hire-date correction moves the start of the first job-history period with it.
 * - Terminated employees can be corrected (S13), including `terminated_at` / `termination_reason` (the last
 *   period's end follows `terminated_at`), but never re-activated; no new job-history period is opened.
 * - Name changes are copied to the linked login account (S2); an email change of an employee WITH an account waits
 *   for confirmation from the new address (G-41, EmailChange); sensitive accounts' email: server command only.
 */
final readonly class UpdateEmployee
{
    public function __construct(
        private AssignmentRules $rules,
        private EmailChange $emailChange,
        private SubmitTwoPersonRequest $twoPerson,
        private DepartmentRules $departments,
    ) {}

    /**
     * @param  array<string, mixed>  $data  validated UpdateEmployeeRequest data, without effective_date
     */
    public function handle(Employee $employee, array $data, ?string $effectiveDate = null, ?User $actor = null): Employee
    {
        return $this->handleWithRequest($employee, $data, $effectiveDate, $actor)['employee'];
    }

    /**
     * As handle(), and also returns the two-person request opened when a FIRST email is given to an account that has
     * already logged in (G-44: the CEO / Deputy approves it, then the G-41 confirmation follows).
     *
     * @param  array<string, mixed>  $data  validated UpdateEmployeeRequest data, without effective_date
     * @return array{employee: Employee, first_email_request: PasswordResetRequest|null}
     */
    public function handleWithRequest(Employee $employee, array $data, ?string $effectiveDate = null, ?User $actor = null): array
    {
        return DB::transaction(function () use ($employee, $data, $effectiveDate, $actor): array {
            // Serialize with concurrent edits / termination of the same employee, then work on fresh data.
            Employee::query()->whereKey($employee->id)->lockForUpdate()->first();
            $employee->refresh();

            $newDepartmentId = $this->changed($data, 'department_id', $employee->department_id);
            $newJobTitleId = $this->changed($data, 'job_title_id', $employee->job_title_id);
            $newEmploymentType = $this->changed($data, 'employment_type', $employee->employment_type->value);

            if ($newDepartmentId !== null) {
                $this->rules->assertActiveDepartment($newDepartmentId);

                // H-26: nobody moves an employee into a department they head (another HR member may).
                if ($actor instanceof User) {
                    $this->departments->assertNoSelfReachOverEmployee($actor, $newDepartmentId, $employee->department_id);
                }
            }
            if ($newJobTitleId !== null) {
                $this->rules->assertActiveJobTitle($newJobTitleId);
            }

            // Before day one, a department / job-title change is a correction of the first period (not a move).
            $notStartedYet = $employee->hire_date->gt(Carbon::today());

            // G-41: with a login account, the email never changes here; it becomes PENDING until the new address
            // confirms (the old address is told). Employees without an account change it directly.
            $pendingEmail = $this->pendingEmail($employee, $data);
            if ($pendingEmail !== null) {
                unset($data['email']);
            }

            $employee->fill($data);

            if ($employee->isDirty('hire_date')) {
                $this->correctHireDate($employee);
            }

            if ($employee->isDirty(['terminated_at', 'termination_reason'])) {
                $this->assertTerminated($employee);
            }

            if (! $employee->isActive() && $employee->isDirty(['hire_date', 'terminated_at'])) {
                $this->correctTerminationDate($employee);
            }

            if (($newDepartmentId !== null || $newJobTitleId !== null || $newEmploymentType !== null) && $employee->isActive()) {
                if ($notStartedYet) {
                    $this->correctFirstPeriod($employee, $effectiveDate);
                } else {
                    $this->recordJobChange($employee, $effectiveDate);
                }
            }

            $employee->save();

            $this->syncAccount($employee);

            $request = null;
            $user = $employee->user;

            if ($pendingEmail !== null && $user !== null) {
                if (($user->email === null || $user->email === '') && $user->last_login_at !== null) {
                    // G-44: a first email for a USED account needs the CEO / Deputy (two people) before anything is mailed.
                    if (! $actor instanceof User) {
                        throw new AuthorizationException;
                    }
                    $request = $this->twoPerson->handle($user, $actor, PasswordResetRequestKind::FirstEmail, $pendingEmail);
                } else {
                    $this->emailChange->request($user, $pendingEmail, 'api');
                }
            }

            return ['employee' => $employee, 'first_email_request' => $request];
        });
    }

    /**
     * The new value of $key if it is sent and differs from $current, otherwise null.
     *
     * @param  array<string, mixed>  $data
     */
    private function changed(array $data, string $key, string $current): ?string
    {
        $value = $data[$key] ?? null;

        return is_string($value) && $value !== $current ? $value : null;
    }

    /**
     * (b) The first job-history period starts on the hire date: move it with the corrected hire date,
     * unless the new date falls after the end of that period (or the start of a later one).
     */
    private function correctHireDate(Employee $employee): void
    {
        $periods = $employee->hasMany(EmployeeJobHistory::class)->orderBy('started_on')->limit(2)->get();
        $first = $periods->first();

        if ($first === null) {
            return;
        }

        // A terminated employee's single (closed) period ends on terminated_at, which is checked by
        // correctTerminationDate() against the possibly corrected values.
        $next = $periods->get(1);
        $latest = $next?->started_on;
        $firstEnd = $next === null && ! $employee->isActive() ? null : $first->ended_on;

        if ($firstEnd !== null && ($latest === null || $firstEnd->lt($latest))) {
            $latest = $firstEnd;
        }

        if ($latest !== null && $employee->hire_date->gt($latest)) {
            throw ValidationException::withMessages([
                'hire_date' => __('employees.hire_date_after_history', ['date' => $latest->toDateString()]),
            ]);
        }

        $first->update(['started_on' => $employee->hire_date->toDateString()]);
    }

    /** (c) The termination date and reason can only be corrected on an already-terminated employee. */
    private function assertTerminated(Employee $employee): void
    {
        if ($employee->getOriginal('status') !== EmployeeStatus::Terminated) {
            throw ValidationException::withMessages([
                'terminated_at' => __('employees.not_terminated'),
            ]);
        }
    }

    /**
     * (c) Same rules as terminating: not before the hire date nor the start of the last job-history
     * period, whose end date follows the termination date.
     */
    private function correctTerminationDate(Employee $employee): void
    {
        $terminatedAt = $employee->terminated_at;

        if ($terminatedAt === null) {
            return;
        }

        if ($terminatedAt->lt($employee->hire_date)) {
            $field = $employee->isDirty('terminated_at') ? 'terminated_at' : 'hire_date';

            throw ValidationException::withMessages([
                $field => $field === 'terminated_at'
                    ? __('employees.terminated_at_too_early', ['date' => $employee->hire_date->toDateString()])
                    : __('employees.hire_date_after_termination', ['date' => $terminatedAt->toDateString()]),
            ]);
        }

        $last = $employee->hasMany(EmployeeJobHistory::class)->orderByDesc('started_on')->first();

        if ($last === null) {
            return;
        }

        if ($terminatedAt->lt($last->started_on)) {
            throw ValidationException::withMessages([
                'terminated_at' => __('employees.terminated_at_too_early', ['date' => $last->started_on->toDateString()]),
            ]);
        }

        $last->update(['ended_on' => $terminatedAt->toDateString()]);
    }

    /**
     * Employee not started yet: the department / job title / employment type of the first (only) period is
     * corrected in place.
     * `effective_date` may only be omitted or equal to the (resulting) hire date.
     */
    private function correctFirstPeriod(Employee $employee, ?string $effectiveDate): void
    {
        if ($effectiveDate !== null && ! Carbon::parse($effectiveDate)->isSameDay($employee->hire_date)) {
            throw ValidationException::withMessages([
                'effective_date' => __('employees.effective_date_not_started', ['date' => $employee->hire_date->toDateString()]),
            ]);
        }

        $actorId = Auth::id();
        $period = [
            'department_id' => $employee->department_id,
            'job_title_id' => $employee->job_title_id,
            'employment_type' => $employee->employment_type,
            'changed_by_user_id' => is_string($actorId) ? $actorId : null,
        ];

        $first = $employee->hasMany(EmployeeJobHistory::class)->orderBy('started_on')->first();

        if ($first !== null) {
            $first->update($period);

            return;
        }

        EmployeeJobHistory::query()->create([
            ...$period,
            'employee_id' => $employee->id,
            'started_on' => $employee->hire_date->toDateString(),
            'ended_on' => null,
        ]);
    }

    /** Called with the new department / job title / employment type already filled on $employee (not yet saved). */
    private function recordJobChange(Employee $employee, ?string $effectiveDate): void
    {
        $effective = Carbon::parse($effectiveDate ?? Carbon::today()->toDateString())->startOfDay();
        $current = $employee->currentJobHistory();

        if ($effective->lt($employee->hire_date)) {
            throw ValidationException::withMessages([
                'effective_date' => __('employees.effective_date_before_hire', ['date' => $employee->hire_date->toDateString()]),
            ]);
        }

        if ($current !== null && $effective->lt($current->started_on)) {
            throw ValidationException::withMessages([
                'effective_date' => __('employees.effective_date_before_current', ['date' => $current->started_on->toDateString()]),
            ]);
        }

        $actorId = Auth::id();
        $period = [
            'department_id' => $employee->department_id,
            'job_title_id' => $employee->job_title_id,
            'employment_type' => $employee->employment_type,
            'changed_by_user_id' => is_string($actorId) ? $actorId : null,
        ];

        if ($current !== null && $effective->equalTo($current->started_on)) {
            $current->update($period);

            return;
        }

        $current?->update(['ended_on' => $effective->copy()->subDay()->toDateString()]);

        EmployeeJobHistory::query()->create([
            ...$period,
            'employee_id' => $employee->id,
            'started_on' => $effective->toDateString(),
            'ended_on' => null,
        ]);
    }

    /**
     * The requested new email when it must go through the G-41 confirmation (the employee has a login account and the
     * address changes); null otherwise. A sensitive account (ceo, deputy_ceo, hr, system_admin) never changes it here,
     * whoever asks (decision (e): the server command identity:change-email only).
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException
     * @throws ValidationException removing the email of an account (it would leave the account without a reset path
     *                             and the two records out of step)
     */
    private function pendingEmail(Employee $employee, array $data): ?string
    {
        $user = $employee->user;

        if ($user === null || ! array_key_exists('email', $data)) {
            return null;
        }

        $new = $data['email'];

        if (is_string($new) && strcasecmp($new, (string) $employee->email) === 0) {
            return null;
        }

        if (RoleGrantGuard::protectedChanges([], array_values(array_filter($user->getRoleNames()->all(), is_string(...))))['added'] !== []) {
            throw new AuthorizationException(__('identity.sensitive_email_server_only'));
        }

        if (! is_string($new) || $new === '') {
            throw ValidationException::withMessages(['email' => __('identity.account_email_required')]);
        }

        return $new;
    }

    /** S2: the linked account keeps the employee's name; its email moves only through EmailChange (G-41). */
    private function syncAccount(Employee $employee): void
    {
        $user = $employee->user;

        if ($user === null) {
            return;
        }

        $user->fill(['name' => $employee->full_name_ar]);

        if ($user->isDirty()) {
            $user->save();
        }
    }
}
