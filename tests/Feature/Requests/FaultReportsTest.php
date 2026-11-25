<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Notifications\Notifications\InAppNotification;
use Modules\Organization\Models\Department;
use Modules\Requests\Enums\FaultStatus;
use Modules\Requests\Models\FaultReport;
use Modules\Requests\Models\RequestAttachment;

require_once __DIR__.'/../Calendar/helpers.php';

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Storage::fake('local');

    $this->parent = Department::factory()->create();
    $this->child = Department::factory()->childOf($this->parent)->create();
    $this->reporter = userWithRoleList();
    $this->reporter->employee->update(['department_id' => $this->child->id]);
});

function makeFaultReport(User $reporter, array $attributes = []): FaultReport
{
    return FaultReport::factory()->forReporter($reporter->employee()->firstOrFail())->create(['reported_by_user_id' => $reporter->id, ...$attributes]);
}

function faultReportPayload(array $overrides = []): array
{
    return ['item_text' => 'طابعة الطابق الثاني', 'location' => 'غرفة 12', 'description' => 'لا تطبع', ...$overrides];
}

describe('POST fault-reports', function () {
    it('records a report for the reporter, open, with the reporter department and a first history entry', function () {
        actingAsUser($this->reporter);

        $response = $this->postJson('/api/v1/fault-reports', faultReportPayload())
            ->assertCreated()
            ->assertJsonPath('data.item_text', 'طابعة الطابق الثاني')
            ->assertJsonPath('data.location', 'غرفة 12')
            ->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.reporter.id', $this->reporter->employee_id)
            ->assertJsonPath('data.department.id', $this->child->id)
            ->assertJsonPath('data.photo', null)
            ->assertJsonCount(1, 'data.history')
            ->assertJsonPath('data.history.0.from_status', null)
            ->assertJsonPath('data.history.0.to_status', 'open');

        $report = FaultReport::query()->findOrFail($response->json('data.id'));
        expect($report->reported_by_user_id)->toBe($this->reporter->id);
    });

    it('stores an optional photo with the content-detected extension', function () {
        actingAsUser($this->reporter);
        $photo = UploadedFile::fake()->create('broken.html', 10, 'image/png'); // PNG content, misleading name

        $response = $this->post('/api/v1/fault-reports', [...faultReportPayload(), 'photo' => $photo], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.photo.original_name', 'broken.html')
            ->assertJsonPath('data.photo.restricted', false);

        $attachment = FaultReport::query()->findOrFail($response->json('data.id'))->attachments()->sole();
        expect($attachment->file_path)->toStartWith("request-attachments/{$response->json('data.id')}/")
            ->toEndWith('.png');
        Storage::disk('local')->assertExists($attachment->file_path);
    });

    it('validates the payload', function (array $payload, string $error) {
        actingAsUser($this->reporter);

        $this->post('/api/v1/fault-reports', faultReportPayload($payload), ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors($error);
    })->with([
        'missing item' => [['item_text' => ''], 'item_text'],
        'missing description' => [['description' => ''], 'description'],
        'photo as PDF' => [['photo' => UploadedFile::fake()->create('scan.pdf', 10, 'application/pdf')], 'photo'],
        'photo over 10 MB' => [['photo' => UploadedFile::fake()->image('big.png')->size(10241)], 'photo'],
    ]);

    it('is refused for an account without an employee record', function () {
        actingAsUser(tap(User::factory()->create())->assignRole(Role::SystemAdmin->value));

        $this->postJson('/api/v1/fault-reports', faultReportPayload())->assertForbidden();
    });

    it('leaves no photo file behind when the report cannot be saved', function () {
        Event::listen('eloquent.created: '.RequestAttachment::class, fn () => throw new RuntimeException('insert failed'));
        actingAsUser($this->reporter);

        $this->post('/api/v1/fault-reports', [...faultReportPayload(), 'photo' => UploadedFile::fake()->create('a.png', 10, 'image/png')], ['Accept' => 'application/json'])
            ->assertServerError();

        expect(FaultReport::query()->count())->toBe(0)
            ->and(Storage::disk('local')->allFiles('request-attachments'))->toBe([]);
    });

    it('notifies the users with fault_reports.manage (HR), but not the reporter', function () {
        Notification::fake();
        $admin = userWithRoleList(Role::Hr);
        $hr = userWithRoleList(Role::Hr);
        $reportingAdmin = userWithRoleList(Role::Hr);
        actingAsUser($reportingAdmin);

        $this->postJson('/api/v1/fault-reports', faultReportPayload())->assertCreated();

        Notification::assertSentTo($admin, InAppNotification::class, fn (InAppNotification $n) => $n->message->kind === 'fault_report.submitted');
        Notification::assertNotSentTo($reportingAdmin, InAppNotification::class);
        Notification::assertSentTo($hr, InAppNotification::class, fn (InAppNotification $n) => $n->message->kind === 'fault_report.submitted'); // HR = old Administration
    });

    it('requires authentication', function () {
        $this->postJson('/api/v1/fault-reports', faultReportPayload())->assertUnauthorized();
    });
});

describe('GET fault-reports', function () {
    it('shows the reporter only their own reports', function () {
        $own = makeFaultReport($this->reporter);
        makeFaultReport(userWithRoleList());
        actingAsUser($this->reporter);

        $this->getJson('/api/v1/fault-reports')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $own->id);
    });

    it('shows the current managers of the recorded department and its ancestors, not other managers', function () {
        $report = makeFaultReport($this->reporter);

        actingAsUser(managerUserOf($this->parent));
        $this->getJson('/api/v1/fault-reports')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $report->id);

        actingAsUser(managerUserOf(Department::factory()->create()));
        $this->getJson('/api/v1/fault-reports')->assertJsonCount(0, 'data');
    });

    it('follows the CURRENT manager and the department recorded at report time', function () {
        $report = makeFaultReport($this->reporter);
        $oldManager = managerUserOf($this->child);
        $newManager = managerUserOf($this->child); // replaces the old manager
        $this->reporter->employee->update(['department_id' => Department::factory()->create()->id]);

        actingAsUser($oldManager);
        $this->getJson("/api/v1/fault-reports/{$report->id}")->assertNotFound(); // M-1 / A.18: a hidden record answers 404

        actingAsUser($newManager);
        $this->getJson("/api/v1/fault-reports/{$report->id}")->assertOk()->assertJsonPath('data.department.id', $this->child->id);
    });

    it('shows HR (fault_reports.manage) every report', function () {
        makeFaultReport($this->reporter);
        makeFaultReport(userWithRoleList());

        actingAsUser(userWithRoleList(Role::Hr));
        $this->getJson('/api/v1/fault-reports')->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 2);
    });

    it('filters by status, department and mine, newest first', function () {
        $this->travelTo('2026-11-18 09:00:00');
        $older = makeFaultReport($this->reporter);
        $this->travelTo('2026-11-19 09:00:00');
        $resolved = makeFaultReport($this->reporter, ['status' => FaultStatus::Resolved]);
        $admin = userWithRoleList(Role::Hr);
        $adminOwn = makeFaultReport($admin);
        actingAsUser($admin);

        $this->getJson('/api/v1/fault-reports')->assertJsonPath('data.0.id', $adminOwn->id)->assertJsonPath('data.2.id', $older->id);
        $this->getJson('/api/v1/fault-reports?status=resolved')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $resolved->id);
        $this->getJson("/api/v1/fault-reports?department_id={$this->child->id}")->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/fault-reports?mine=1')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $adminOwn->id);
        $this->getJson('/api/v1/fault-reports?status=broken')->assertUnprocessable()->assertJsonValidationErrors('status');
    });

    it('is refused for an account without an employee record and without fault_reports.manage', function () {
        actingAsUser(tap(User::factory()->create())->assignRole(Role::SystemAdmin->value));

        $this->getJson('/api/v1/fault-reports')->assertForbidden();
    });

    it('requires authentication', function () {
        $this->getJson('/api/v1/fault-reports')->assertUnauthorized();
    });
});

describe('GET fault-reports/{id}', function () {
    it('shows the report with its history to the allowed users', function (string $who) {
        $report = makeFaultReport($this->reporter);
        $viewer = match ($who) {
            'reporter' => $this->reporter,
            'manager' => managerUserOf($this->child),
            'hr' => userWithRoleList(Role::Hr),
        };
        actingAsUser($viewer);

        $this->getJson("/api/v1/fault-reports/{$report->id}")->assertOk()->assertJsonPath('data.id', $report->id)->assertJsonStructure(['data' => ['history']]);
    })->with(['reporter', 'manager', 'hr']);

    it('refuses everyone else', function (string $who) {
        $report = makeFaultReport($this->reporter);
        actingAsUser(match ($who) {
            'colleague' => userWithRoleList(),
            'other manager' => managerUserOf(Department::factory()->create()),
        });

        $this->getJson("/api/v1/fault-reports/{$report->id}")->assertNotFound(); // M-1 / A.18: a hidden record answers 404
    })->with(['colleague', 'other manager']);

    it('hides everything but "attached" from a viewer who may not open a restricted attachment (E5)', function () {
        $report = makeFaultReport($this->reporter);
        $attachment = RequestAttachment::factory()->attachedTo($report)->restricted()->pdf()->create();

        actingAsUser(managerUserOf($this->child));
        expect($this->getJson("/api/v1/fault-reports/{$report->id}")->assertOk()->json('data.photo'))
            ->toBe(['id' => $attachment->id, 'restricted' => true, 'view' => 'restricted']);

        actingAsUser($this->reporter);
        $this->getJson("/api/v1/fault-reports/{$report->id}")->assertJsonPath('data.photo.original_name', 'report.pdf');
    });

    it('returns 404 for an unknown report', function () {
        actingAsUser(userWithRoleList(Role::Hr));

        $this->getJson('/api/v1/fault-reports/0195f3b0-0000-7000-8000-000000000000')->assertNotFound();
    });
});

describe('POST fault-reports/{id}/status', function () {
    it('moves a report through its statuses and records the history', function () {
        $report = makeFaultReport($this->reporter);
        $admin = actingAsUser(userWithRoleList(Role::Hr));
        $this->travelTo('2026-11-19 10:00:00');

        $this->postJson("/api/v1/fault-reports/{$report->id}/status", ['status' => 'in_progress'])
            ->assertOk()
            ->assertJsonPath('data.status', 'in_progress')
            ->assertJsonPath('data.resolved_at', null);

        $this->postJson("/api/v1/fault-reports/{$report->id}/status", ['status' => 'resolved', 'note' => 'تم استبدال الحبر'], ['Accept-Language' => 'en'])
            ->assertOk()
            ->assertJsonPath('data.status', 'resolved')
            ->assertJsonPath('data.status_label', 'Resolved')
            ->assertJsonPath('data.status_note', 'تم استبدال الحبر')
            ->assertJsonPath('data.handled_by.id', $admin->id)
            ->assertJsonPath('data.resolved_at', '2026-11-19T10:00:00+03:00')
            ->assertJsonCount(2, 'data.history') // the factory report has no initial entry
            ->assertJsonPath('data.history.1.from_status', 'in_progress')
            ->assertJsonPath('data.history.1.changed_by.id', $admin->id);
    });

    it('can close a report directly from open as not a fault, with a required note', function () {
        $report = makeFaultReport($this->reporter);
        actingAsUser(userWithRoleList(Role::Hr));
        $url = "/api/v1/fault-reports/{$report->id}/status";

        $this->postJson($url, ['status' => 'closed_not_fault'])->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->postJson($url, ['status' => 'closed_not_fault', 'note' => 'الجهاز يعمل'])->assertOk()->assertJsonPath('data.status', 'closed_not_fault');
    });

    it('refuses moves that are not allowed', function (FaultStatus $from, string $to) {
        $report = makeFaultReport($this->reporter, ['status' => $from]);
        actingAsUser(userWithRoleList(Role::Hr));

        $this->postJson("/api/v1/fault-reports/{$report->id}/status", ['status' => $to, 'note' => 'x'])
            ->assertUnprocessable()->assertJsonValidationErrors('status');

        expect($report->refresh()->status)->toBe($from);
    })->with([
        'reopening a resolved report' => [FaultStatus::Resolved, 'in_progress'],
        'reopening a closed report' => [FaultStatus::ClosedNotFault, 'resolved'],
        'same status' => [FaultStatus::InProgress, 'in_progress'],
        'back to open' => [FaultStatus::InProgress, 'open'],
        'unknown status' => [FaultStatus::Open, 'fixed'],
    ]);

    it('is only allowed with fault_reports.manage', function (string $who) {
        $report = makeFaultReport($this->reporter);
        actingAsUser(match ($who) {
            'reporter' => $this->reporter,
            'manager' => managerUserOf($this->child),
        });

        $this->postJson("/api/v1/fault-reports/{$report->id}/status", ['status' => 'in_progress'])->assertForbidden();
    })->with(['reporter', 'manager']);

    it('notifies the reporter of the new status', function () {
        Notification::fake();
        $report = makeFaultReport($this->reporter);
        actingAsUser(userWithRoleList(Role::Hr));

        $this->postJson("/api/v1/fault-reports/{$report->id}/status", ['status' => 'in_progress'])->assertOk();

        Notification::assertSentTo($this->reporter, InAppNotification::class, fn (InAppNotification $n) => $n->message->kind === 'fault_report.status_changed'
            && $n->message->subjectId === $report->id
            && $n->message->translatedParams === ['status' => 'requests.fault_status.in_progress']);
    });

    it('does not notify a reporter who changed the status of their own report', function () {
        Notification::fake();
        $admin = userWithRoleList(Role::Hr);
        $report = makeFaultReport($admin);
        actingAsUser($admin);

        $this->postJson("/api/v1/fault-reports/{$report->id}/status", ['status' => 'in_progress'])->assertOk();

        Notification::assertNothingSentTo($admin);
    });
});
