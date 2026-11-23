<?php

declare(strict_types=1);

use Database\Seeders\DefaultScheduleSeeder;
use Database\Seeders\LeaveSetupSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Modules\Identity\Models\User;

/*
| End-to-end leave and requests flow (leave, approvals, delegation, refunds, administrative needs, fault reports,
| termination), driven ONLY through the HTTP API. The only direct writes are the seeders (roles, leave
| setup with the default chains, default company schedule) and the first hr / administration accounts.
| Notifications are real database notifications (no fakes).
|
| Calendar: weekend = Friday. Today is Sunday 2026-11-22 (Asia/Baghdad).
*/

beforeEach(function () {
    $this->travelTo('2026-11-22 10:00:00');
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(LeaveSetupSeeder::class);
    $this->seed(DefaultScheduleSeeder::class);
    Storage::fake('local');

    User::factory()->create(['email' => 'hr@company.test'])->assignRole('hr');
    User::factory()->create(['email' => 'admin@company.test'])->assignRole('hr');
});

/** One API request with the given Bearer token (or none); resets the cached auth user between requests. */
function lf(string $method, string $uri, ?string $token = null, array $data = []): TestResponse
{
    app('auth')->forgetGuards();

    $test = test();
    $test->withoutToken();

    if ($token !== null) {
        $test->withToken($token);
    }

    return $test->json($method, '/api/v1/'.$uri, $data);
}

/** Multipart variant (file uploads). */
function lfUpload(string $uri, string $token, array $data): TestResponse
{
    app('auth')->forgetGuards();

    return test()->withoutToken()->withToken($token)->post('/api/v1/'.$uri, $data, ['Accept' => 'application/json']);
}

function lfLogin(string $login, string $password): string
{
    return lf('POST', 'auth/login', data: ['login' => $login, 'password' => $password])->assertOk()->json('data.token');
}

/**
 * Hires an employee through the API, logs in and changes the temporary password.
 *
 * @return array{id: string, user_id: string, token: string, number: string, password: string}
 */
function lfHire(string $hrToken, string $number, string $departmentId, string $jobTitleId): array
{
    $response = lf('POST', 'employees', $hrToken, [
        'employee_number' => $number,
        'full_name_ar' => 'موظف '.$number,
        'full_name_en' => 'Employee '.$number,
        'gender' => 'male',
        'department_id' => $departmentId,
        'job_title_id' => $jobTitleId,
        'hire_date' => '2025-01-01',
        'employment_type' => 'permanent',
        'email' => strtolower($number).'@company.test',
    ])->assertCreated();

    $temporary = $response->json('account.temporary_password');
    $token = lf('POST', 'auth/change-password', lfLogin($number, $temporary), [
        'current_password' => $temporary, 'password' => 'Passw0rd'.$number, 'password_confirmation' => 'Passw0rd'.$number,
    ])->assertOk()->json('data.token');

    return ['id' => $response->json('data.id'), 'user_id' => $response->json('account.user_id'), 'token' => $token, 'number' => $number, 'password' => 'Passw0rd'.$number];
}

/** @return list<string> kinds of my notifications, oldest first */
function lfKinds(string $token): array
{
    return array_reverse(collect(lf('GET', 'notifications?per_page=100', $token)->assertOk()->json('data'))->pluck('kind')->all());
}

/** The pending step id of a request (as seen by someone allowed to see it). */
function lfPendingStep(string $uri, string $token): string
{
    $steps = lf('GET', $uri, $token)->assertOk()->json('data.approval.steps');

    return collect($steps)->firstWhere('status', 'pending')['id'];
}

function lfAvailable(string $employeeId, string $token, string $code = 'annual', string $date = '2026-11-22'): float
{
    $balance = collect(lf('GET', "employees/{$employeeId}/leave-balances?date={$date}", $token)->assertOk()->json('data'))
        ->firstWhere('leave_type.code', $code);

    return (float) $balance['available'];
}

it('runs the leave and requests flow end to end through the API', function () {
    $hr = lfLogin('hr@company.test', 'password1');
    $admin = lfLogin('admin@company.test', 'password1');

    // ── 1. Organization, people, opening balance ─────────────────────────────────────────────────
    $gmId = lf('POST', 'departments', $hr, ['code' => 'GM', 'name_ar' => 'الإدارة العامة'])->assertCreated()->json('data.id');
    $itId = lf('POST', 'departments', $hr, ['code' => 'IT', 'name_ar' => 'تقنية المعلومات', 'parent_id' => $gmId])->assertCreated()->json('data.id');
    $jobId = lf('POST', 'job-titles', $hr, ['name_ar' => 'مبرمج'])->assertCreated()->json('data.id');

    $manager = lfHire($hr, 'M100', $itId, $jobId);
    $employee = lfHire($hr, 'E200', $itId, $jobId);
    $colleague = lfHire($hr, 'C300', $itId, $jobId);
    lf('PATCH', "departments/{$itId}", $hr, ['manager_employee_id' => $manager['id']])->assertOk();

    lf('PATCH', 'auth/me/locale', $employee['token'], ['locale' => 'en'])->assertOk();

    $types = collect(lf('GET', 'leave-types?per_page=100', $employee['token'])->assertOk()->json('data'))->keyBy('code');
    $annualId = $types['annual']['id'];
    $sickId = $types['sick']['id'];

    lf('POST', "employees/{$employee['id']}/leave-balances/opening", $hr, [
        'leave_type_id' => $annualId, 'amount' => 10, 'reason' => 'Go-live balance',
    ])->assertSuccessful();
    $startBalance = lfAvailable($employee['id'], $hr);

    // ── 2. Annual leave: quote, submit, manager → HR, balance −3, notifications ───────────────────
    $spec = ['leave_type_id' => $annualId, 'starts_on' => '2026-11-23', 'ends_on' => '2026-11-25'];
    lf('POST', 'leave-requests/quote', $employee['token'], $spec)->assertOk()
        ->assertJsonPath('data.amount', 3)
        ->assertJsonPath('data.sufficient', true);

    $annualReq = lf('POST', 'leave-requests', $employee['token'], [...$spec, 'reason' => 'Family trip'])->assertCreated()->json('data.id');

    $managerInbox = lf('GET', 'approvals/inbox', $manager['token'])->assertOk()->json('data');
    expect(collect($managerInbox)->pluck('request.subject_id')->all())->toBe([$annualReq]);

    lf('POST', 'approval-steps/'.$managerInbox[0]['step']['id'].'/approve', $manager['token'])->assertOk();
    $hrInbox = lf('GET', 'approvals/inbox', $hr)->assertOk()->json('data');
    expect(collect($hrInbox)->pluck('request.subject_id')->all())->toBe([$annualReq]);
    lf('POST', 'approval-steps/'.$hrInbox[0]['step']['id'].'/approve', $hr)->assertOk();

    lf('GET', "leave-requests/{$annualReq}", $employee['token'])->assertOk()->assertJsonPath('data.status', 'approved');
    expect(lfAvailable($employee['id'], $hr))->toBe($startBalance - 3)
        ->and(lfKinds($manager['token']))->toContain('approval.step_activated')
        ->and(lfKinds($employee['token']))->toContain('approval.approved');

    $approvedNote = collect(lf('GET', 'notifications', $employee['token'])->json('data'))->firstWhere('kind', 'approval.approved');
    expect($approvedNote['title'])->toBe('Request approved'); // E's language (en)

    // ── 3. Sick leave without the report: blocked at HR until uploaded; privacy; D5 copy ─────────
    $medicalTypeId = lf('POST', 'document-types', $hr, ['name_ar' => 'تقرير طبي', 'visible_to_manager' => false])->assertCreated()->json('data.id');
    lf('PATCH', "leave-types/{$sickId}", $hr, ['attachment_document_type_id' => $medicalTypeId])->assertOk();

    $sickReq = lf('POST', 'leave-requests', $employee['token'], [
        'leave_type_id' => $sickId, 'starts_on' => '2026-11-18', 'ends_on' => '2026-11-19', 'reason' => 'Flu, doctor visit',
    ])->assertCreated()->json('data.id');
    $sickUri = "leave-requests/{$sickReq}";

    lf('POST', 'approval-steps/'.lfPendingStep($sickUri, $hr).'/approve', $manager['token'])->assertOk();

    $hrStep = lfPendingStep($sickUri, $hr);
    lf('POST', "approval-steps/{$hrStep}/approve", $hr)->assertUnprocessable();
    expect(lfKinds($employee['token']))->toContain('leave_attachment_missing')
        ->and(lfKinds($hr))->toContain('leave_attachment_missing');

    lfUpload("{$sickUri}/attachments", $employee['token'], [
        'file' => UploadedFile::fake()->create('report.pdf', 50, 'application/pdf'),
    ])->assertSuccessful();
    $attachmentId = lf('GET', $sickUri, $employee['token'])->assertJsonPath('data.attachments.0.original_name', 'report.pdf')->json('data.attachments.0.id');
    lf('POST', "approval-steps/{$hrStep}/approve", $hr)->assertOk();
    lf('GET', $sickUri, $employee['token'])->assertJsonPath('data.status', 'approved');

    $managerView = lf('GET', $sickUri, $manager['token'])->assertOk();
    expect($managerView->json('data.reason'))->toBeNull()
        ->and($managerView->json('data.attachments.0'))->toBe(['id' => $attachmentId, 'restricted' => true, 'view' => 'restricted']);
    lf('GET', "attachments/{$attachmentId}/download", $manager['token'])->assertNotFound(); // Forbidden = unknown
    lf('GET', "attachments/{$attachmentId}/download", $employee['token'])->assertOk();

    $ownDocs = collect(lf('GET', "employees/{$employee['id']}/documents", $employee['token'])->assertOk()->json('data'));
    $copy = $ownDocs->firstWhere('document_type_id', $medicalTypeId) ?? $ownDocs->firstWhere('document_type.id', $medicalTypeId);
    expect($copy)->not->toBeNull();
    expect(collect(lf('GET', "employees/{$employee['id']}/documents", $manager['token'])->assertOk()->json('data'))->pluck('id')->all())
        ->not->toContain($copy['id']);

    // ── 4. Delegation: the delegate approves on behalf of the manager ────────────────────────────
    lf('POST', 'delegations', $manager['token'], [
        'delegate_employee_id' => $colleague['id'], 'starts_on' => '2026-11-22', 'ends_on' => '2026-11-30',
    ])->assertCreated();

    $delegatedReq = lf('POST', 'leave-requests', $employee['token'], [
        'leave_type_id' => $annualId, 'starts_on' => '2026-11-29', 'ends_on' => '2026-11-29',
    ])->assertCreated()->json('data.id');
    $delegatedUri = "leave-requests/{$delegatedReq}";

    lf('POST', 'approval-steps/'.lfPendingStep($delegatedUri, $hr).'/approve', $colleague['token'])->assertOk();
    lf('POST', 'approval-steps/'.lfPendingStep($delegatedUri, $hr).'/approve', $hr)->assertOk();

    $timeline = lf('GET', $delegatedUri, $employee['token'])->assertJsonPath('data.status', 'approved')->json('data.approval.timeline');
    $delegateDecision = collect($timeline)->firstWhere('type', 'approved');
    expect($delegateDecision['on_behalf_of_employee_id'])->toBe($manager['id']);

    // ── 5. A holiday inside approved leave is refunded (E4) ──────────────────────────────────────
    $beforeHoliday = lfAvailable($employee['id'], $hr);
    lf('POST', 'holidays', $hr, ['name_ar' => 'عطلة طارئة', 'starts_on' => '2026-11-24'])->assertCreated();

    expect(lfAvailable($employee['id'], $hr))->toBe($beforeHoliday + 1)
        ->and(collect(lf('GET', "leave-requests/{$annualReq}", $employee['token'])->json('data.approval.timeline'))->pluck('type')->all())->toContain('refunded')
        ->and(lfKinds($employee['token']))->toContain('leave_refunded')
        ->and(lfKinds($hr))->toContain('leave_refunded');

    // ── 6. Withdraw a pending request; cancel an approved future one (refund, HR notified) ───────
    $pendingReq = lf('POST', 'leave-requests', $employee['token'], [
        'leave_type_id' => $annualId, 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-01',
    ])->assertCreated()->json('data.id');
    lf('POST', "leave-requests/{$pendingReq}/withdraw", $employee['token'])->assertOk()->assertJsonPath('data.status', 'cancelled');

    $beforeCancel = lfAvailable($employee['id'], $hr);
    lf('POST', "leave-requests/{$delegatedReq}/cancel", $employee['token'], ['reason' => 'Plans changed'])->assertOk()->assertJsonPath('data.status', 'cancelled');
    expect(lfAvailable($employee['id'], $hr))->toBe($beforeCancel + 1)
        ->and(lfKinds($hr))->toContain('leave_cancelled');

    // ── 7. Administrative need: manager → Administration completes it with a note ────────────────
    $needId = lf('POST', 'administrative-needs', $employee['token'], ['title' => 'شاشة إضافية', 'description' => 'للعمل على تقارير'])
        ->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');
    $needUri = "administrative-needs/{$needId}";
    lf('POST', 'approval-steps/'.lfPendingStep($needUri, $hr).'/approve', $manager['token'])->assertOk();
    lf('POST', 'approval-steps/'.lfPendingStep($needUri, $hr).'/approve', $admin, ['note' => 'سُلّمت الشاشة'])->assertOk();

    lf('GET', $needUri, $employee['token'])->assertOk()
        ->assertJsonPath('data.status', 'completed')
        ->assertJsonPath('data.completion_note', 'سُلّمت الشاشة');
    expect(lfKinds($employee['token']))->toContain('approval.completed');

    // ── 8. Fault report: Administration notified, status flow, reporter notified ─────────────────
    $faultId = lf('POST', 'fault-reports', $employee['token'], ['item_text' => 'طابعة', 'description' => 'لا تطبع'])
        ->assertCreated()->json('data.id');
    expect(lfKinds($admin))->toContain('fault_report.submitted');

    lf('POST', "fault-reports/{$faultId}/status", $admin, ['status' => 'in_progress'])->assertOk();
    lf('POST', "fault-reports/{$faultId}/status", $admin, ['status' => 'resolved', 'note' => 'تم تبديل الحبر'])->assertOk();
    lf('GET', "fault-reports/{$faultId}", $manager['token'])->assertOk()->assertJsonPath('data.status', 'resolved');
    expect(array_count_values(lfKinds($employee['token']))['fault_report.status_changed'] ?? 0)->toBe(2);

    // ── 9. Termination: pending and future approved leave cancelled, login refused ───────────────
    $stillPending = lf('POST', 'leave-requests', $employee['token'], [
        'leave_type_id' => $annualId, 'starts_on' => '2026-12-02', 'ends_on' => '2026-12-02',
    ])->assertCreated()->json('data.id');
    $futureApproved = lf('POST', 'leave-requests', $employee['token'], [
        'leave_type_id' => $annualId, 'starts_on' => '2026-12-06', 'ends_on' => '2026-12-06',
    ])->assertCreated()->json('data.id');
    lf('POST', 'approval-steps/'.lfPendingStep("leave-requests/{$futureApproved}", $hr).'/approve', $manager['token'])->assertOk();
    lf('POST', 'approval-steps/'.lfPendingStep("leave-requests/{$futureApproved}", $hr).'/approve', $hr)->assertOk();

    lf('POST', "employees/{$employee['id']}/terminate", $hr, ['terminated_at' => '2026-11-22', 'termination_reason' => 'Resigned'])->assertOk();

    lf('GET', "leave-requests/{$stillPending}", $hr)->assertOk()->assertJsonPath('data.status', 'cancelled');
    lf('GET', "leave-requests/{$futureApproved}", $hr)->assertOk()->assertJsonPath('data.status', 'cancelled');
    lf('GET', "leave-requests/{$annualReq}", $hr)->assertOk()->assertJsonPath('data.status', 'cancelled'); // 23–25 Nov: after the termination date (E6)
    lf('GET', $sickUri, $hr)->assertOk()->assertJsonPath('data.status', 'approved'); // 18–19 Nov: before it, kept
    lf('POST', 'auth/login', data: ['login' => $employee['number'], 'password' => $employee['password']])->assertUnprocessable();
});
