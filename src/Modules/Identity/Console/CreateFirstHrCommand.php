<?php

declare(strict_types=1);

namespace Modules\Identity\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Employees\Actions\CreateEmployee;
use Modules\Employees\Enums\EmploymentType;
use Modules\Employees\Enums\Gender;
use Modules\Identity\Enums\Role;
use Modules\Identity\Events\ProtectedRolesChanged;
use Modules\Identity\Models\User;
use Modules\Identity\Rules\EmailNotTaken;
use Modules\Identity\Services\RoleGrantGuard;
use Modules\Organization\Actions\CreateJobTitle;
use Modules\Organization\Models\Department;
use Modules\Organization\Models\JobTitle;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;

/**
 * V52: the first HR member, from the server. On a fresh install only the system admin exists, and it cannot create
 * employees (an account without an employee record only holds system_admin; HR needs an employee). This creates the
 * department and job title when missing, the employee through CreateEmployee (same rules, numbering, job history and
 * account as the app) and grants hr, all in one transaction. It refuses as soon as any account holds hr: afterwards
 * HR adds employees in the app and the CEO / system admin grants roles. Audited; the one-time password is printed once.
 */
final class CreateFirstHrCommand extends Command
{
    protected $signature = 'identity:create-first-hr
        {--name= : Full name in Arabic}
        {--name-en= : Full name in English (optional)}
        {--email= : Login email (also the employee email)}
        {--gender= : male or female}
        {--department-code=HR : Department code; an existing active department is reused}
        {--department=الموارد البشرية : Department name in Arabic (only when the department is created)}
        {--job-title=موظف موارد بشرية : Job title in Arabic; an existing one is reused}
        {--hire-date= : Hire date YYYY-MM-DD (default: today)}';

    protected $description = 'Create the first HR member (employee + account with the hr role) on a fresh install; refuses once any HR account exists; audited';

    public function handle(CreateEmployee $createEmployee, CreateJobTitle $createJobTitle, AuditLogger $audit): int
    {
        $input = [
            'name' => trim((string) $this->option('name')),
            'name_en' => trim((string) $this->option('name-en')),
            'email' => mb_strtolower(trim((string) $this->option('email'))),
            'gender' => (string) $this->option('gender'),
            'department_code' => trim((string) $this->option('department-code')),
            'department' => trim((string) $this->option('department')),
            'job_title' => trim((string) $this->option('job-title')),
            'hire_date' => (string) ($this->option('hire-date') ?: now()->toDateString()),
        ];

        $validator = Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'name_en' => ['nullable', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', new EmailNotTaken],
            'gender' => ['required', Rule::enum(Gender::class)],
            'department_code' => ['required', 'string', 'max:32'],
            'department' => ['required', 'string', 'max:255'],
            'job_title' => ['required', 'string', 'max:255'],
            'hire_date' => ['required', 'date_format:Y-m-d'],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->toArray() as $field => $messages) {
                $this->error("{$field}: ".implode(' ', array_map(strval(...), (array) $messages)));
            }

            return self::FAILURE;
        }

        try {
            $result = DB::transaction(function () use ($input, $createEmployee, $createJobTitle, $audit): ?array {
                // One run at a time, so two concurrent runs never both see "no HR yet".
                DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['identity:create-first-hr']);

                if (User::role(Role::Hr->value)->exists()) {
                    return null;
                }

                $department = Department::query()->where('code', $input['department_code'])->first()
                    ?? Department::query()->create(['code' => $input['department_code'], 'name_ar' => $input['department'], 'is_active' => true]);

                if (! $department->is_active) {
                    throw ValidationException::withMessages(['department' => 'The department '.$department->code.' is inactive.']);
                }

                $jobTitle = JobTitle::query()->where('name_ar', $input['job_title'])->first()
                    ?? $createJobTitle->handle(['name_ar' => $input['job_title']]);

                $created = $createEmployee->handle([
                    'full_name_ar' => $input['name'],
                    'full_name_en' => $input['name_en'] !== '' ? $input['name_en'] : null,
                    'gender' => $input['gender'],
                    'email' => $input['email'],
                    'department_id' => $department->id,
                    'job_title_id' => $jobTitle->id,
                    'hire_date' => $input['hire_date'],
                    'employment_type' => EmploymentType::permanent()->value,
                ]);

                $user = $created['user'];
                $old = array_values(array_filter($user->getRoleNames()->all(), is_string(...)));
                $new = array_values(array_unique([...$old, Role::Hr->value]));
                RoleGrantGuard::checkCombination($new);
                RoleGrantGuard::checkAccountType($user, $new);
                $user->assignRole(Role::Hr->value);
                sort($old);
                sort($new);

                $audit->record(AuditAction::RolesChanged, $user, old: ['roles' => $old], new: ['roles' => $new], meta: ['via' => 'console', 'command' => 'identity:create-first-hr']);
                ProtectedRolesChanged::dispatch($user->id, [Role::Hr->value], [], null);

                return ['user' => $user, 'employee' => $created['employee'], 'password' => $created['temporary_password']];
            });
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->error("{$field}: ".implode(' ', $messages));
            }

            return self::FAILURE;
        }

        if ($result === null) {
            $this->error('An HR account already exists: add employees in the app, and grant roles there (CEO / system admin).');

            return self::FAILURE;
        }

        $this->info("HR member created: {$result['user']->email} (employee {$result['employee']->employee_number}).");
        $this->line("One-time password: {$result['password']}");
        $this->warn('It is shown only now: give it to the HR member, who should change it after signing in.');

        return self::SUCCESS;
    }
}
