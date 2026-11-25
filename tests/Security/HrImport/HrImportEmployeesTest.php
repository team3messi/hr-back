<?php

declare(strict_types=1);

/*
 * SECURITY SPEC: HR go-live import of EMPLOYEES (owner request, 2026-11-24; FULL tier, security review). Specs first.
 * Contract picks: HrImportSupport.php.
 * Pins:
 *  (happy) new employees are created with the file's values; an optional account email creates an account holding no
 *      protected role; the manager flag makes the new employee head of a department without a head;
 *  (b) all-or-nothing: one invalid row → confirm 422, nothing written; a failure in the middle of the apply rolls
 *      everything back; a row that became invalid after the preview (re-validation) → 422, nothing written;
 *  (d) no silent overwrite: an existing employee number is needs_choice; confirm without a choice → 422, nothing
 *      written; skip → the existing employee untouched; update → the existing employee updated (audited);
 *      a manager flag for a department that already has a head is needs_choice too (skip keeps the head);
 *  (f) the single endpoint's rules: a duplicate email or an employee number with '@' is a row error; the same number
 *      twice in the file is never two employees; nobody appoints themselves head through the import (H-03 / G-07).
 *  (accounts, owner 2026-11-24; V36) each new account's temporary password is returned once in the confirm response;
 *      it opens the account at once (V36: no forced change); it is never in the preview, GET hr-imports/{id}, the audit,
 *      the log or any database row.
 * Tagged: fails today (no hr-imports routes).
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;

require_once __DIR__.'/HrImportSupport.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-24 10:00:00');
    $this->x = hiWorld();
});

function hiNew(): string
{
    return 'IMP-'.strtoupper(Str::random(6));
}

it('HR-IMPORT employees (happy): creates the employees, a linked account without protected roles, and a head for a headless department', function () {
    $x = $this->x;
    [$a, $b] = [hiNew(), hiNew()];
    $id = hiImport($x->w->hr, 'employees', hiXlsx('employees', [
        hiEmp($a, 'OPS', 'محاسب استيراد', ['مدير القسم' => 'نعم', 'بريد الحساب' => "acc.{$a}@example.test"]),
        hiEmp($b, 'IT', 'محاسب استيراد', ['الجنس' => 'female', 'نوع التوظيف' => 'part_time']),
    ]));
    expect(hiRowStatus($x->w->hr, $id, 2))->toBe('ok')->and(hiRowStatus($x->w->hr, $id, 3))->toBe('ok');
    $r = hiConfirm($x->w->hr, $id);
    expect($r->status())->toBe(200, 'HR-IMPORT employees: confirm answered '.$r->status())
        ->and($r->json('data.status'))->toBe('applied');

    $ea = Employee::query()->where('employee_number', $a)->first();
    $eb = Employee::query()->where('employee_number', $b)->first();
    expect($ea)->not->toBeNull()->and($eb)->not->toBeNull()
        ->and($ea->full_name_ar)->toBe('موظف '.$a)
        ->and($ea->department_id)->toBe($x->ops->id)
        ->and($eb->gender->value)->toBe('female')
        ->and($eb->employment_type->value)->toBe('part_time')
        ->and($x->ops->fresh()->manager_employee_id)->toBe($ea->id, 'HR-IMPORT employees: the manager flag did not make the new employee head');
    $user = $ea->user;
    expect($user)->not->toBeNull('HR-IMPORT employees: no account for the account email')
        ->and(array_intersect($user->getRoleNames()->all(), ['ceo', 'deputy_ceo', 'hr', 'system_admin', 'storekeeper']))->toBe([], 'HR-IMPORT employees: the import granted a role');
    expect($eb->user)->toBeNull('HR-IMPORT employees: an account was created without an account email');
});

it('HR-IMPORT employees (b): one invalid row → confirm 422 and nothing written', function () {
    $x = $this->x;
    $id = hiImport($x->w->hr, 'employees', hiXlsx('employees', [
        hiEmp(hiNew(), 'OPS', 'محاسب استيراد'),
        hiEmp(hiNew(), 'NO-SUCH-DEPT', 'محاسب استيراد'),
    ]));
    expect(hiRowStatus($x->w->hr, $id, 3))->toBe('error', 'HR-IMPORT employees (b): an unknown department code is not a row error');
    $before = hiFootprint();
    expect(hiConfirm($x->w->hr, $id)->status())->toBe(422, 'HR-IMPORT employees (b): confirm with an error row was accepted')
        ->and(hiFootprint())->toBe($before, 'HR-IMPORT employees (b): something was written');
});

it('HR-IMPORT employees (b): a failure in the middle of the apply rolls everything back', function () {
    $x = $this->x;
    $id = hiImport($x->w->hr, 'employees', hiXlsx('employees', [
        hiEmp(hiNew(), 'OPS', 'محاسب استيراد'), hiEmp(hiNew(), 'OPS', 'محاسب استيراد'), hiEmp(hiNew(), 'IT', 'محاسب استيراد'),
    ]));
    $before = hiFootprint();
    $created = 0;
    Employee::created(function () use (&$created): void {
        if (++$created === 2) {
            throw new RuntimeException('simulated failure in the middle of the apply');
        }
    });
    try {
        $status = hiConfirm($x->w->hr, $id)->status();
    } catch (Throwable) {
        $status = 500;
    }
    expect($status)->not->toBe(200, 'HR-IMPORT employees (b): a failed apply answered 200')
        ->and(hiFootprint())->toBe($before, 'HR-IMPORT employees (b): a failed apply left part of the rows')
        ->and(hiShow($x->w->hr, $id)->json('data.status'))->not->toBe('applied');
});

it('HR-IMPORT employees (b): a row that became invalid after the preview is re-validated at confirm (422, nothing written)', function () {
    $x = $this->x;
    $late = hiNew();
    $id = hiImport($x->w->hr, 'employees', hiXlsx('employees', [hiEmp(hiNew(), 'OPS', 'محاسب استيراد'), hiEmp($late, 'OPS', 'محاسب استيراد')]));
    Employee::factory()->inDepartment($x->w->it)->create(['employee_number' => $late]); // taken meanwhile
    $before = hiFootprint();
    expect(hiConfirm($x->w->hr, $id)->status())->toBe(422, 'HR-IMPORT employees (b): confirm did not re-validate')
        ->and(hiFootprint())->toBe($before);
});

it('HR-IMPORT employees (d): an existing employee number needs a choice; no choice → 422; skip keeps it; update changes it', function () {
    $x = $this->x;
    $existing = $x->w->colleague->fresh()->employee;
    $name = $existing->full_name_ar;
    $file = hiXlsx('employees', [hiEmp((string) $existing->employee_number, 'IT', 'محاسب استيراد', ['الاسم بالعربية' => 'اسم جديد مستورد', 'البريد الإلكتروني' => $x->w->colleague->email])]);

    $id = hiImport($x->w->hr, 'employees', $file);
    expect(hiRowStatus($x->w->hr, $id, 2))->toBe('needs_choice', 'HR-IMPORT employees (d): an existing number is not a conflict');
    $before = hiFootprint();
    expect(hiConfirm($x->w->hr, $id)->status())->toBe(422, 'HR-IMPORT employees (d): confirm without a choice was accepted')
        ->and(hiFootprint())->toBe($before)
        ->and($existing->fresh()->full_name_ar)->toBe($name, 'HR-IMPORT employees (d): the existing employee was overwritten silently');
    expect(hiChoices($x->w->hr, $id, [['row' => 2, 'action' => 'skip']])->status())->toBe(200)
        ->and(hiConfirm($x->w->hr, $id)->status())->toBe(200)
        ->and($existing->fresh()->full_name_ar)->toBe($name, 'HR-IMPORT employees (d): skip changed the existing employee');

    $id = hiImport($x->w->hr, 'employees', $file);
    expect(hiChoices($x->w->hr, $id, [['row' => 2, 'action' => 'update']])->status())->toBe(200)
        ->and(hiConfirm($x->w->hr, $id)->status())->toBe(200)
        ->and($existing->fresh()->full_name_ar)->toBe('اسم جديد مستورد', 'HR-IMPORT employees (d): update did not apply');
});

it('HR-IMPORT employees (d): a manager flag for a department that already has a head needs a choice; skip keeps the head', function () {
    $x = $this->x;
    $head = $x->it->manager_employee_id;
    expect($head)->not->toBeNull('setup: IT has a head');
    $id = hiImport($x->w->hr, 'employees', hiXlsx('employees', [hiEmp(hiNew(), 'IT', 'محاسب استيراد', ['مدير القسم' => 'نعم'])]));
    expect(hiRowStatus($x->w->hr, $id, 2))->toBe('needs_choice', 'HR-IMPORT employees (d): replacing a head is not a conflict');
    expect(hiConfirm($x->w->hr, $id)->status())->toBe(422)
        ->and($x->it->fresh()->manager_employee_id)->toBe($head);
    hiChoices($x->w->hr, $id, [['row' => 2, 'action' => 'skip']]);
    hiConfirm($x->w->hr, $id);
    expect($x->it->fresh()->manager_employee_id)->toBe($head, 'HR-IMPORT employees (d): the head was replaced silently');
});

it('HR-IMPORT employees (f): the single endpoint\'s rules apply (duplicate email, @ in the number, a number twice in the file)', function () {
    $x = $this->x;
    $dup = hiNew();
    $id = hiImport($x->w->hr, 'employees', hiXlsx('employees', [
        hiEmp(hiNew(), 'OPS', 'محاسب استيراد', ['البريد الإلكتروني' => $x->w->hr->email]), // row 2: email taken
        hiEmp('a@b', 'OPS', 'محاسب استيراد'),                                              // row 3: @ in the number
        hiEmp($dup, 'OPS', 'محاسب استيراد'),                                               // rows 4 and 5: the same number twice
        hiEmp($dup, 'IT', 'محاسب استيراد', ['البريد الإلكتروني' => 'other.'.$dup.'@example.test']),
    ]));
    expect(hiRowStatus($x->w->hr, $id, 2))->toBe('error', 'HR-IMPORT employees (f): a taken email is accepted')
        ->and(hiRowStatus($x->w->hr, $id, 3))->toBe('error', 'HR-IMPORT employees (f): an employee number with @ is accepted')
        ->and([hiRowStatus($x->w->hr, $id, 4), hiRowStatus($x->w->hr, $id, 5)])->toContain('error');
    $before = hiFootprint();
    expect(hiConfirm($x->w->hr, $id)->status())->toBe(422)->and(hiFootprint())->toBe($before);
    expect(Employee::query()->where('employee_number', $dup)->count())->toBe(0);
});

it('HR-IMPORT employees (f): nobody appoints themselves head through the import (H-03 / G-07)', function () {
    $x = $this->x;
    $me = $x->w->hr->fresh()->employee;
    $id = hiImport($x->w->hr, 'employees', hiXlsx('employees', [hiEmp((string) $me->employee_number, 'OPS', 'محاسب استيراد', [
        'الاسم بالعربية' => $me->full_name_ar, 'البريد الإلكتروني' => $x->w->hr->email, 'مدير القسم' => 'نعم',
    ])]));
    hiChoices($x->w->hr, $id, [['row' => 2, 'action' => 'update']]);
    $before = hiFootprint();
    expect(hiConfirm($x->w->hr, $id)->status())->toBeIn([403, 422], 'HR-IMPORT employees (f): an HR member made themselves head through the import')
        ->and($x->ops->fresh()->manager_employee_id)->not->toBe($me->id)
        ->and(hiFootprint())->toBe($before);
});

it('HR-IMPORT employees (accounts): the temporary password is returned once in the confirm answer, and never stored, audited, logged or shown again', function () {
    $x = $this->x;
    $number = hiNew();
    $email = 'acc.'.strtolower($number).'@example.test';
    $log = storage_path('logs/laravel.log');
    $logBefore = is_file($log) ? (int) filesize($log) : 0;
    $id = hiImport($x->w->hr, 'employees', hiXlsx('employees', [hiEmp($number, 'OPS', 'محاسب استيراد', ['بريد الحساب' => $email])]));
    $preview = (string) hiShow($x->w->hr, $id)->getContent();
    $r = hiConfirm($x->w->hr, $id);
    expect($r->status())->toBe(200, 'setup: confirm answered '.$r->status());

    $accounts = collect((array) $r->json('data.accounts'));
    $row = $accounts->firstWhere('employee_number', $number);
    $temp = is_array($row) ? (string) ($row['temporary_password'] ?? '') : '';
    expect($accounts)->toHaveCount(1, 'HR-IMPORT accounts: the confirm answer does not list exactly the new account')
        ->and($temp)->not->toBe('', 'HR-IMPORT accounts: no temporary password in the confirm answer');

    $user = User::query()->where('email', $email)->first();
    expect($user)->not->toBeNull()
        // V36 (client decision): no forced password change; the account works at once with the given password.
        ->and((bool) $user->must_change_password)->toBeFalse('HR-IMPORT accounts: the new account is still forced to change its password (V36)')
        ->and(Hash::check($temp, (string) $user->password))->toBeTrue('HR-IMPORT accounts: the returned password does not open the account');

    expect(str_contains($preview, $temp))->toBeFalse('HR-IMPORT accounts: the password is in the preview')
        ->and(str_contains((string) hiShow($x->w->hr, $id)->getContent(), $temp))->toBeFalse('HR-IMPORT accounts: GET hr-imports/{id} shows the password again')
        ->and(DB::table('audit_logs')->get()->contains(fn ($a) => str_contains(json_encode($a, JSON_UNESCAPED_UNICODE), $temp)))->toBeFalse('HR-IMPORT accounts: the password is in the audit');
    $logAfter = is_file($log) ? (string) file_get_contents($log, false, null, $logBefore) : '';
    expect(str_contains($logAfter, $temp))->toBeFalse('HR-IMPORT accounts: the password is in the log');

    // Nowhere in the database in the clear (every table, every row as text).
    $hits = [];
    foreach (DB::select("select table_name from information_schema.tables where table_schema = current_schema() and table_type = 'BASE TABLE'") as $t) {
        $table = $t->table_name;
        if (DB::selectOne("select count(*) as n from \"{$table}\" as t where t::text like ?", ['%'.$temp.'%'])->n > 0) {
            $hits[] = $table;
        }
    }
    expect($hits)->toBe([], 'HR-IMPORT accounts: the temporary password is stored in the clear in '.implode(', ', $hits));
});
