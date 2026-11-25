<?php

declare(strict_types=1);

/*
 * SECURITY SPEC: final security review (part B), HR go-live imports V35 (2026-11-25). Specs first; fixed and
 * untagged 2026-11-25. Contract picks: HrImportSupport.php.
 *
 *  FR-HI1 (medium) An account email on an existing TERMINATED employee creates an ACTIVE login account. The account
 *         rules never activate the account of a terminated employee (SetAccountActive: account_employee_terminated).
 *  FR-HI2 (medium) The manager flag appoints a department head without `organization.manage` (sensitive, H-03): the
 *         single endpoint (PATCH departments/{id}) requires it; the import checks only employees.manage.
 *  FR-HI3 (low)    An account email on an existing employee creates a login account without `accounts.manage`
 *         (sensitive). No single endpoint gives an existing employee an account; the import should at least require it.
 *  FR-HI4 (low)    An APPLIED import keeps its parsed rows forever (salaries, emails, phones) and GET hr-imports/{id}
 *         still returns them; the resource documents the rows as present "until applied, expired or pruned", and the
 *         prune only sweeps unapplied imports.
 *  FR-HI5 (low)    Salary oracle: for an uploader WITHOUT employees.view_financial (F6: salary absent for them), a
 *         contract row matching an existing contract is `skipped` (unchanged) only when its salary equals the stored one,
 *         else `needs_choice`: the row status reveals the stored salary.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Employees\Models\Contract;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Spatie\Permission\Models\Role as SpatieRole;
use Spatie\Permission\PermissionRegistrar;

require_once __DIR__.'/HrImportSupport.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-24 10:00:00');
    $this->x = hiWorld();
});

function frHrLoses(string $permission): void
{
    SpatieRole::query()->where('name', 'hr')->get()->each(fn (SpatieRole $r) => $r->revokePermissionTo($permission));
    app(PermissionRegistrar::class)->forgetCachedPermissions();
}

/** A row repeating the stored employee exactly, plus $extra. */
function frSameEmp(Employee $e, string $deptCode, array $extra = []): array
{
    return hiEmp((string) $e->employee_number, $deptCode, 'محاسب استيراد', [
        'الاسم بالعربية' => $e->full_name_ar, 'الاسم بالإنجليزية' => (string) $e->full_name_en, 'الجنس' => $e->gender->value,
        'نوع التوظيف' => $e->employment_type->value, 'الجوال' => (string) $e->phone, 'البريد الإلكتروني' => (string) $e->email, ...$extra,
    ]);
}

it('FR-HI1: an import never gives a terminated employee an active login account', function () {
    $x = $this->x;
    $term = Employee::factory()->terminated()->inDepartment($x->ops)->create([
        'hire_date' => '2020-01-01', 'job_title_id' => $x->jobTitle->id, 'terminated_at' => '2026-10-01',
    ]);
    expect($term->user)->toBeNull('setup: the terminated employee already has an account');

    $id = hiImport($x->w->hr, 'employees', hiXlsx('employees', [frSameEmp($term, 'OPS', ['بريد الحساب' => 'former.'.Str::lower(Str::random(6)).'@example.test'])]));
    hiChoices($x->w->hr, $id, [['row' => 2, 'action' => 'update']]);
    hiConfirm($x->w->hr, $id);

    expect(User::query()->where('employee_id', $term->id)->where('is_active', true)->exists())
        ->toBeFalse('FR-HI1: the import created an active login account for a terminated employee');
});

it('FR-HI2: the manager flag needs organization.manage, like PATCH departments/{id}', function () {
    $x = $this->x;
    frHrLoses('organization.manage');
    $hr = $x->w->hr->fresh();
    expect($hr->can('organization.manage'))->toBeFalse('setup')
        ->and($hr->can('employees.manage'))->toBeTrue('setup')
        ->and($hr->can(HI_PERMISSION))->toBeTrue('setup')
        ->and($x->ops->fresh()->manager_employee_id)->toBeNull('setup: OPS already has a head');

    // The single endpoint refuses this HR member.
    $other = Employee::factory()->inDepartment($x->ops)->create(['hire_date' => '2020-01-01']);
    hiAs($hr);
    expect(test()->patchJson("/api/v1/departments/{$x->ops->id}", ['manager_employee_id' => $other->id])->status())->toBe(403, 'setup: the single endpoint lets HR without organization.manage appoint a head');

    $number = 'IMP-'.strtoupper(Str::random(6));
    $id = hiImport($hr, 'employees', hiXlsx('employees', [hiEmp($number, 'OPS', 'محاسب استيراد', ['مدير القسم' => 'نعم'])]));
    hiConfirm($hr, $id);

    expect($x->ops->fresh()->manager_employee_id)->toBeNull('FR-HI2: the import appointed a department head without organization.manage');
});

it('FR-HI3: an account for an existing employee needs accounts.manage', function () {
    $x = $this->x;
    frHrLoses('accounts.manage');
    $hr = $x->w->hr->fresh();
    expect($hr->can('accounts.manage'))->toBeFalse('setup')->and($hr->can('employees.manage'))->toBeTrue('setup');

    $e = Employee::factory()->inDepartment($x->ops)->create(['hire_date' => '2020-01-01', 'job_title_id' => $x->jobTitle->id]);
    expect($e->user)->toBeNull('setup');
    $id = hiImport($hr, 'employees', hiXlsx('employees', [frSameEmp($e, 'OPS', ['بريد الحساب' => 'acc.'.Str::lower(Str::random(6)).'@example.test'])]));
    hiChoices($hr, $id, [['row' => 2, 'action' => 'update']]);
    hiConfirm($hr, $id);

    expect(User::query()->where('employee_id', $e->id)->exists())
        ->toBeFalse('FR-HI3: the import created a login account for an existing employee without accounts.manage');
});

it('FR-HI4: an applied import keeps no parsed rows (no salary, email or phone) and shows none', function () {
    $x = $this->x;
    $emp = $x->w->employee->fresh()->employee;
    $id = hiImport($x->w->hr, 'contracts', hiXlsx('contracts', [hiCon((string) $emp->employee_number, '2027-01-01', '2027-12-31', 7654321)]));
    expect(hiConfirm($x->w->hr, $id)->status())->toBe(200, 'setup: the import was not applied');

    $show = hiShow($x->w->hr, $id);
    expect($show->status())->toBeIn([200, 404])
        ->and(str_contains((string) $show->getContent(), '7654321'))->toBeFalse('FR-HI4: GET hr-imports/{id} still shows the imported salary after apply')
        ->and(DB::table('hr_import_rows')->where('hr_import_id', $id)->count())->toBe(0, 'FR-HI4: the applied import keeps its parsed rows');
});

it('FR-HI5: without employees.view_financial the row status does not reveal the stored salary', function () {
    $x = $this->x;
    frHrLoses('employees.view_financial');
    $hr = $x->w->hr->fresh();
    expect($hr->can('employees.view_financial'))->toBeFalse('setup')->and($hr->can('contracts.manage'))->toBeTrue('setup');

    $emp = $x->w->employee->fresh()->employee;
    Contract::factory()->create(['employee_id' => $emp->id, 'type' => 'fixed_term', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'salary' => '1234567.00']);
    $n = (string) $emp->employee_number;

    $right = hiImport($hr, 'contracts', hiXlsx('contracts', [hiCon($n, '2026-01-01', '2026-12-31', 1234567)]));
    $wrong = hiImport($hr, 'contracts', hiXlsx('contracts', [hiCon($n, '2026-01-01', '2026-12-31', 1000)]));

    expect(hiRowStatus($hr, $right, 2))->toBe(hiRowStatus($hr, $wrong, 2), 'FR-HI5: the row status differs with the guessed salary (salary oracle)');
});
