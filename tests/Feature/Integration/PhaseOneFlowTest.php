<?php

declare(strict_types=1);

use Database\Seeders\DefaultScheduleSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Modules\Identity\Models\User;

/*
| End-to-end foundation flow (organization, employees, documents), driven ONLY through the HTTP API. The only direct writes are
| the seeders (roles, default company schedule) and the first hr / administration accounts.
*/

beforeEach(function () {
    $this->travelTo('2026-11-22 10:00:00'); // Sunday (working day), Asia/Baghdad
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(DefaultScheduleSeeder::class);
    Storage::fake('local');

    User::factory()->create(['email' => 'hr@company.test'])->assignRole('hr');
    User::factory()->create(['email' => 'admin@company.test'])->assignRole('hr');
});

/** Sends one API request with the given Bearer token (or none), resetting the cached auth user between requests. */
function api(string $method, string $uri, ?string $token = null, array $data = []): TestResponse
{
    app('auth')->forgetGuards();

    $test = test();
    $test->withoutToken();

    if ($token !== null) {
        $test->withToken($token);
    }

    return $test->json($method, '/api/v1/'.$uri, $data);
}

function loginToken(string $login, string $password): string
{
    return api('POST', 'auth/login', data: ['login' => $login, 'password' => $password])->assertOk()->json('data.token');
}

/** POST auth/refresh with only the HttpOnly refresh cookie (no Bearer token). */
function refreshSession(string $refreshToken): TestResponse
{
    app('auth')->forgetGuards();

    return test()->withoutToken()->withCredentials()->withUnencryptedCookie('hr_refresh_token', $refreshToken)
        ->postJson('/api/v1/auth/refresh');
}

/** Creates an employee via the API and returns [employee id, user id, temporary password]. */
function hireEmployee(string $hrToken, string $number, string $departmentId, string $jobTitleId): array
{
    $response = api('POST', 'employees', $hrToken, [
        'employee_number' => $number,
        'full_name_ar' => 'موظف '.$number,
        'gender' => 'male',
        'department_id' => $departmentId,
        'job_title_id' => $jobTitleId,
        'hire_date' => '2025-01-01',
        'employment_type' => 'permanent',
        'email' => strtolower($number).'@company.test',
    ])->assertCreated();

    return [$response->json('data.id'), $response->json('account.user_id'), $response->json('account.temporary_password')];
}

it('runs the foundation flow end to end through the API', function () {
    // 1. HR builds the organization and hires an employee.
    $hr = loginToken('hr@company.test', 'password1');

    $parentId = api('POST', 'departments', $hr, ['code' => 'GM', 'name_ar' => 'الإدارة العامة'])->assertCreated()->json('data.id');
    $childId = api('POST', 'departments', $hr, ['code' => 'IT', 'name_ar' => 'تقنية المعلومات', 'parent_id' => $parentId])->assertCreated()->json('data.id');
    $otherDeptId = api('POST', 'departments', $hr, ['code' => 'FIN', 'name_ar' => 'المالية'])->assertCreated()->json('data.id');
    $jobTitleId = api('POST', 'job-titles', $hr, ['name_ar' => 'مبرمج'])->assertCreated()->json('data.id');

    [$employeeId, $employeeUserId, $tempPassword] = hireEmployee($hr, 'E1001', $childId, $jobTitleId);
    [$managerId, , $managerTemp] = hireEmployee($hr, 'E1000', $parentId, $jobTitleId);
    [$outsiderId] = hireEmployee($hr, 'E2000', $otherDeptId, $jobTitleId);

    expect($tempPassword)->toBeString()->not->toBeEmpty();

    // 2. First login by employee number with the temporary password; forced password change.
    $login = api('POST', 'auth/login', data: ['login' => 'E1001', 'password' => $tempPassword])
        ->assertOk()->assertJsonPath('data.expires_in', 900);
    $employee = $login->json('data.token');
    $employeeRefresh = $login->getCookie('hr_refresh_token', decrypt: false)?->getValue();
    expect($employeeRefresh)->toBeString()->not->toBeEmpty();

    // V36: no forced change: the new account works at once with the password it was given.
    api('GET', 'auth/me', $employee)->assertOk()->assertJsonPath('data.must_change_password', false);
    api('GET', 'me/profile', $employee)->assertOk();

    // Changing the password ends every session and starts a new one for this device (new token + cookie).
    $changed = api('POST', 'auth/change-password', $employee, [
        'current_password' => $tempPassword, 'password' => 'MyNewPass1', 'password_confirmation' => 'MyNewPass1',
    ])->assertOk();
    api('GET', 'auth/me', $employee)->assertUnauthorized();
    $employee = $changed->json('data.token');
    $employeeRefresh = $changed->getCookie('hr_refresh_token', decrypt: false)?->getValue();

    api('GET', 'me/profile', $employee)->assertOk()->assertJsonPath('data.id', $employeeId);

    // HR records a contract (managers must never see contracts).
    api('POST', "employees/{$employeeId}/contracts", $hr, ['type' => 'permanent', 'starts_on' => '2025-01-01'])->assertCreated();

    // 3. Department manager rights over the subtree.
    api('PATCH', "departments/{$parentId}", $hr, ['manager_employee_id' => $managerId])->assertOk();

    $manager = loginToken('E1000', $managerTemp);
    $manager = api('POST', 'auth/change-password', $manager, [
        'current_password' => $managerTemp, 'password' => 'Manager99x', 'password_confirmation' => 'Manager99x',
    ])->assertOk()->json('data.token');

    api('GET', 'auth/me', $manager)->assertOk()
        ->assertJsonPath('data.managed_department_ids', fn (array $ids) => collect($ids)->sort()->values()->all() === collect([$parentId, $childId])->sort()->values()->all());

    $visibleIds = api('GET', 'employees?per_page=100', $manager)->assertOk()->json('data.*.id');
    expect($visibleIds)->toContain($employeeId)->not->toContain($outsiderId);

    api('GET', "employees/{$employeeId}", $manager)->assertOk();
    api('GET', "employees/{$outsiderId}", $manager)->assertNotFound(); // A.18
    api('GET', "employees/{$employeeId}/contracts", $manager)->assertForbidden();
    api('GET', "employees/{$employeeId}/contracts", $employee)->assertOk()->assertJsonCount(1, 'data');

    // 4. Documents: the manager sees only types visible to managers; the employee sees all of their own.
    $visibleTypeId = api('POST', 'document-types', $hr, ['name_ar' => 'الهوية', 'visible_to_manager' => true])->assertCreated()->json('data.id');
    $hiddenTypeId = api('POST', 'document-types', $hr, ['name_ar' => 'تقرير طبي', 'visible_to_manager' => false])->assertCreated()->json('data.id');

    $visibleDocId = api('POST', "employees/{$employeeId}/documents", $hr, [
        'document_type_id' => $visibleTypeId, 'file' => UploadedFile::fake()->create('id.pdf', 100, 'application/pdf'),
    ])->assertCreated()->json('data.id');
    $hiddenDocId = api('POST', "employees/{$employeeId}/documents", $hr, [
        'document_type_id' => $hiddenTypeId, 'file' => UploadedFile::fake()->create('medical.pdf', 100, 'application/pdf'),
    ])->assertCreated()->json('data.id');

    expect(api('GET', "employees/{$employeeId}/documents", $manager)->assertOk()->json('data.*.id'))->toBe([$visibleDocId])
        ->and(api('GET', "employees/{$employeeId}/documents", $employee)->assertOk()->json('data.*.id'))->toEqualCanonicalizing([$visibleDocId, $hiddenDocId]);

    api('GET', "documents/{$hiddenDocId}/download", $manager)->assertNotFound(); // Forbidden = unknown

    $url = api('GET', "documents/{$hiddenDocId}/download", $employee)->assertOk()->json('data.url');
    app('auth')->forgetGuards();
    $this->withoutToken()->get($url)->assertOk()->assertDownload('medical.pdf');

    // 5. Calendar: company schedule and a holiday created through the API.
    api('GET', "employees/{$employeeId}/schedule?date=2026-11-22", $hr)->assertOk()
        ->assertJsonPath('data.source', 'company')
        ->assertJsonPath('data.is_working_day', true)
        ->assertJsonPath('data.hours.duration_minutes', 480);

    api('POST', 'holidays', $hr, ['name_ar' => 'عطلة رسمية', 'starts_on' => '2026-11-24'])->assertCreated();

    $days = collect(api('GET', 'calendar/working-days?from=2026-11-22&to=2026-11-28', $employee)->assertOk()->json('data'))->keyBy('date');
    expect($days['2026-11-24']['is_holiday'])->toBeTrue()
        ->and($days['2026-11-24']['is_working_day'])->toBeFalse()
        ->and($days['2026-11-27']['is_weekend'])->toBeTrue()   // Friday
        ->and($days['2026-11-23']['is_working_day'])->toBeTrue();

    // 6. Access tokens live 15 minutes; the refresh cookie (from change-password) renews them.
    $this->travel(16)->minutes();
    api('GET', 'auth/me', $employee)->assertUnauthorized();

    $refreshed = refreshSession((string) $employeeRefresh)->assertOk()->assertJsonPath('data.user.id', $employeeUserId);
    $employee = $refreshed->json('data.token');
    $employeeRefresh = $refreshed->getCookie('hr_refresh_token', decrypt: false)?->getValue();
    api('GET', 'me/profile', $employee)->assertOk();

    // Termination disables the account everywhere, including the refresh cookie.
    $hr = loginToken('hr@company.test', 'password1');
    api('POST', "employees/{$employeeId}/terminate", $hr, ['terminated_at' => '2026-11-22', 'termination_reason' => 'Resigned'])->assertOk();

    api('GET', 'auth/me', $employee)->assertUnauthorized();
    refreshSession((string) $employeeRefresh)->assertUnauthorized();
    api('POST', 'auth/login', data: ['login' => 'E1001', 'password' => 'MyNewPass1'])->assertUnprocessable();

    // The audit log (administration) shows the key events.
    $admin = loginToken('admin@company.test', 'password1');
    $audit = fn (string $query): array => api('GET', 'audit-logs?per_page=100&'.$query, $admin)->assertOk()->json('data');

    expect($audit("action=created&subject_id={$employeeId}"))->toHaveCount(1)
        ->and($audit("action=login_succeeded&actor_user_id={$employeeUserId}"))->toHaveCount(1)
        ->and($audit("action=password_changed&subject_id={$employeeUserId}"))->toHaveCount(1)
        ->and($audit("action=document_downloaded&subject_id={$hiddenDocId}"))->toHaveCount(1)
        ->and(collect($audit("action=updated&subject_id={$employeeId}"))->pluck('new_values.status')->all())->toContain('terminated');
});
