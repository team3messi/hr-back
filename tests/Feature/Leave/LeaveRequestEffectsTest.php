<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Modules\Calendar\Models\Holiday;
use Modules\Documents\Models\DocumentType;
use Modules\Documents\Models\EmployeeDocument;
use Modules\Employees\Actions\TerminateEmployee;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Leave\Enums\DayPart;
use Modules\Leave\Enums\LeaveRequestStatus;
use Modules\Leave\Events\LeaveAttachmentMissing;
use Modules\Leave\Events\LeaveRefunded;
use Modules\Leave\Models\LeaveRequest;
use Modules\Shared\Services\Settings;
use Modules\Workflow\Contracts\AbsenceChecker;
use Modules\Workflow\Enums\ApprovalEventType;
use Modules\Workflow\Enums\InstanceStatus;

require_once __DIR__.'/Support/helpers.php';

beforeEach(function () {
    lvSetup();
    Storage::fake('local');
    $this->travelTo('2026-11-19 10:00:00');
    $this->team = lvTeam();
});

/** Submits through the API as $user and returns the request. */
function lvSubmitAs(User $user, array $payload, string $code = 'annual', array $files = []): LeaveRequest
{
    Sanctum::actingAs($user);
    $response = test()->post('/api/v1/leave-requests', ['leave_type_id' => lvType($code)->id, ...$payload, ...($files === [] ? [] : ['attachments' => $files])], ['Accept' => 'application/json'])
        ->assertCreated();

    return LeaveRequest::query()->findOrFail($response->json('data.id'));
}

describe('sick leave: report, privacy and copy (E5, D5, D6)', function () {
    it('lets the manager approve without the report, but refuses HR final approval until it is attached', function () {
        Event::fake([LeaveAttachmentMissing::class]);
        $request = lvSubmitAs($this->team['user'], ['starts_on' => '2026-11-17', 'ends_on' => '2026-11-18', 'reason' => 'Flu'], 'sick');

        lvApprove($request, $this->team['managerUser']);
        Event::assertDispatched(LeaveAttachmentMissing::class, fn (LeaveAttachmentMissing $e): bool => $e->leaveRequestId === $request->id);

        expect(fn () => lvApprove($request, $this->team['hr']))->toThrow(ValidationException::class)
            ->and($request->fresh()?->status)->toBe(LeaveRequestStatus::Pending);

        Sanctum::actingAs($this->team['user']);
        $this->post("/api/v1/leave-requests/{$request->id}/attachments", ['file' => UploadedFile::fake()->create('report.pdf', 50, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.id', $request->id)
            ->assertJsonPath('data.has_attachment', true)
            ->assertJsonPath('data.attachments.0.restricted', true)
            ->assertJsonPath('data.attachments.0.original_name', 'report.pdf');

        lvApprove($request, $this->team['hr']);
        expect($request->fresh()?->status)->toBe(LeaveRequestStatus::Approved);
    });

    it('does not remind when the report is already there or not required', function () {
        Event::fake([LeaveAttachmentMissing::class]);
        lvSubmitAs($this->team['user'], ['starts_on' => '2026-11-18'], 'sick'); // 1 day: no report needed
        $withReport = lvSubmitAs($this->team['user'], ['starts_on' => '2026-11-16', 'ends_on' => '2026-11-17'], 'sick', [UploadedFile::fake()->create('r.pdf', 10, 'application/pdf')]);

        lvApprove(LeaveRequest::query()->where('amount', 1)->firstOrFail(), $this->team['managerUser']);
        lvApprove($withReport, $this->team['managerUser']);

        Event::assertNotDispatched(LeaveAttachmentMissing::class);
    });

    it('hides the reason and the report from the manager, not from the employee and HR', function () {
        $request = lvSubmitAs($this->team['user'], ['starts_on' => '2026-11-17', 'ends_on' => '2026-11-18', 'reason' => 'Flu'], 'sick', [UploadedFile::fake()->create('report.pdf', 10, 'application/pdf')]);

        Sanctum::actingAs($this->team['managerUser']);
        $this->getJson("/api/v1/leave-requests/{$request->id}")
            ->assertOk()
            ->assertJsonPath('data.reason', null)
            ->assertJsonPath('data.has_attachment', true)
            ->assertJsonPath('data.attachments.0', ['id' => $request->attachments()->firstOrFail()->id, 'restricted' => true]);

        foreach ([$this->team['user'], $this->team['hr']] as $viewer) {
            Sanctum::actingAs($viewer);
            $this->getJson("/api/v1/leave-requests/{$request->id}")
                ->assertJsonPath('data.reason', 'Flu')
                ->assertJsonPath('data.attachments.0.original_name', 'report.pdf');
        }
    });

    it('copies the attachments to the employee documents on final approval when the type has a document type', function () {
        $documentType = DocumentType::factory()->create();
        lvType('sick')->update(['attachment_document_type_id' => $documentType->id]);
        $request = lvSubmitAs($this->team['user'], ['starts_on' => '2026-11-17', 'ends_on' => '2026-11-18'], 'sick', [UploadedFile::fake()->create('report.pdf', 10, 'application/pdf')]);

        lvApprove($request, $this->team['managerUser']);
        expect(EmployeeDocument::query()->count())->toBe(0);
        lvApprove($request, $this->team['hr']);

        expect(EmployeeDocument::query()->sole())
            ->employee_id->toBe($this->team['employee']->id)
            ->document_type_id->toBe($documentType->id);
    });

    it('lets only the employee (while pending) or HR add attachments', function () {
        $request = lvSubmitAs($this->team['user'], ['starts_on' => '2026-11-17', 'ends_on' => '2026-11-18'], 'sick');
        $file = fn () => ['file' => UploadedFile::fake()->create('r.pdf', 10, 'application/pdf')];

        Sanctum::actingAs($this->team['managerUser']);
        $this->post("/api/v1/leave-requests/{$request->id}/attachments", $file(), ['Accept' => 'application/json'])->assertForbidden();

        Sanctum::actingAs($this->team['hr']);
        $this->post("/api/v1/leave-requests/{$request->id}/attachments", ['file' => UploadedFile::fake()->create('x.exe', 10, 'application/x-msdownload')], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->post("/api/v1/leave-requests/{$request->id}/attachments", $file(), ['Accept' => 'application/json'])->assertCreated();
    });
});

describe('leave calendar (D4, E8)', function () {
    it('shows the manager\'s subtree with restricted types as "on leave", HR everything', function () {
        lvRequest($this->team['employee'], lvType('annual'), ['2026-11-22', '2026-11-23']);
        lvRequest($this->team['employee'], lvType('sick'), ['2026-11-25'], LeaveRequestStatus::Pending);
        lvRequest($this->team['employee'], lvType('annual'), ['2026-11-26'], LeaveRequestStatus::Rejected);
        lvRequest($this->team['manager'], lvType('annual'), ['2026-11-24']);
        lvRequest(lvEmployee(), lvType('annual'), ['2026-11-24']);

        Sanctum::actingAs($this->team['managerUser']);
        $rows = $this->getJson('/api/v1/leave-calendar?from=2026-11-01&to=2026-11-30')->assertOk()->json('data');

        expect($rows)->toHaveCount(2)
            ->and($rows[0]['leave_type']['code'])->toBe('annual')
            ->and($rows[0]['days'])->toHaveCount(2)
            ->and($rows[1]['leave_type'])->toBeNull()
            ->and($rows[1]['status'])->toBe('pending');

        Sanctum::actingAs(w2User([Role::Administration]));
        $rows = $this->getJson('/api/v1/leave-calendar?from=2026-11-01&to=2026-11-30')->assertOk()->json('data');
        expect($rows)->toHaveCount(4)
            ->and(collect($rows)->pluck('leave_type.code')->filter()->values()->all())->toContain('sick');
    });

    it('limits the range to 93 days and is forbidden to non-managers', function () {
        Sanctum::actingAs($this->team['hr']);
        $this->getJson('/api/v1/leave-calendar?from=2026-01-01&to=2026-04-05')->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->getJson('/api/v1/leave-calendar?from=2026-01-01&to=2026-04-03')->assertOk();

        Sanctum::actingAs($this->team['user']);
        $this->getJson('/api/v1/leave-calendar?from=2026-11-01&to=2026-11-30')->assertForbidden();
    });
});

it('reports approved full and half-day leave as absence for rerouting, not hourly or pending leave (R19)', function () {
    $checker = app(AbsenceChecker::class);
    $employee = $this->team['employee'];
    lvRequest($employee, lvType('annual'), ['2026-11-22']);
    lvRequest($employee, lvType('annual'), ['2026-11-23'], part: DayPart::FirstHalf);
    lvRequest($employee, lvType('annual'), ['2026-11-24'], LeaveRequestStatus::Pending);
    lvRequest($employee, lvType('hourly'), ['2026-11-25'], part: DayPart::Hours, amountPerDay: 60, startsAt: '09:00', endsAt: '10:00');

    expect($checker->isAbsentOn($employee, CarbonImmutable::parse('2026-11-22')))->toBeTrue()
        ->and($checker->isAbsentOn($employee, CarbonImmutable::parse('2026-11-23')))->toBeTrue()
        ->and($checker->isAbsentOn($employee, CarbonImmutable::parse('2026-11-24')))->toBeFalse()
        ->and($checker->isAbsentOn($employee, CarbonImmutable::parse('2026-11-25')))->toBeFalse();
});

describe('automatic refunds (E4)', function () {
    it('refunds days that become a holiday, with a timeline event and a notification event', function () {
        Event::fake([LeaveRefunded::class]);
        $request = lvSubmitAs($this->team['user'], ['starts_on' => '2026-11-22', 'ends_on' => '2026-11-24']);
        lvApprove($request, $this->team['managerUser']);
        lvApprove($request, $this->team['hr']);
        $maternity = lvRequest(lvEmployee(), lvType('maternity'), ['2026-11-23']);

        Holiday::factory()->create(['starts_on' => '2026-11-23', 'ends_on' => '2026-11-23', 'repeats_yearly' => false]);

        expect($request->fresh()?->amount)->toBe(2.0)
            ->and($request->days()->where('is_active', true)->pluck('date')->map->toDateString()->all())->toBe(['2026-11-22', '2026-11-24'])
            ->and($maternity->days()->where('is_active', true)->count())->toBe(1)
            ->and(lvAvailable($this->team['employee'], 'annual'))->toBe(17.25);

        $event = $request->approvalInstance()->firstOrFail()->events()->where('type', ApprovalEventType::Refunded)->sole();
        expect($event->meta)->toMatchArray(['dates' => ['2026-11-23'], 'amount' => 1, 'reason' => 'holiday']);
        Event::assertDispatched(LeaveRefunded::class, fn (LeaveRefunded $e): bool => $e->leaveRequestId === $request->id && $e->dates === ['2026-11-23'] && $e->reason === 'holiday');
    });

    it('refunds days that become weekend days and keeps a fully refunded request with amount 0', function () {
        Event::fake([LeaveRefunded::class]);
        $saturday = lvRequest($this->team['employee'], lvType('annual'), ['2026-11-21']);
        $sunday = lvRequest($this->team['employee'], lvType('annual'), ['2026-11-22']);

        app(Settings::class)->set('weekend_days', [5, 6]); // outside a transaction: SettingChanged fires at once

        expect($saturday->fresh())->status->toBe(LeaveRequestStatus::Approved)->amount->toBe(0.0)
            ->and($sunday->fresh()?->amount)->toBe(1.0);
        Event::assertDispatched(LeaveRefunded::class, fn (LeaveRefunded $e): bool => $e->leaveRequestId === $saturday->id && $e->reason === 'weekend');
        Event::assertDispatchedTimes(LeaveRefunded::class, 1);
    });

    it('refunds after commit when the weekend changes inside a transaction, and not at all on rollback', function () {
        $saturday = lvRequest($this->team['employee'], lvType('annual'), ['2026-11-21']);

        try {
            DB::transaction(function (): void {
                app(Settings::class)->set('weekend_days', [5, 6]);

                throw new RuntimeException('rolled back');
            });
        } catch (RuntimeException) {
        }

        expect($saturday->fresh()?->amount)->toBe(1.0);

        DB::transaction(fn () => app(Settings::class)->set('weekend_days', [5, 6]));

        expect($saturday->fresh()?->amount)->toBe(0.0);
    });
});

describe('termination (E6)', function () {
    it('cancels pending and future approved leave and shortens leave spanning the termination date', function () {
        $pending = lvSubmitAs($this->team['user'], ['starts_on' => '2026-11-29']);
        $future = lvSubmitAs($this->team['user'], ['starts_on' => '2026-12-01']);
        lvApprove($future, $this->team['managerUser']);
        lvApprove($future, $this->team['hr']);
        $spanning = lvSubmitAs($this->team['user'], ['starts_on' => '2026-11-22', 'ends_on' => '2026-11-26']);
        lvApprove($spanning, $this->team['managerUser']);
        lvApprove($spanning, $this->team['hr']);
        $past = lvRequest($this->team['employee'], lvType('annual'), ['2026-11-10']);

        app(TerminateEmployee::class)->handle($this->team['employee'], '2026-11-23', 'Resigned');

        expect($pending->fresh()?->status)->toBe(LeaveRequestStatus::Cancelled)
            ->and($pending->approvalInstance()->firstOrFail()->status)->toBe(InstanceStatus::Cancelled)
            ->and($future->fresh()?->status)->toBe(LeaveRequestStatus::Cancelled)
            ->and($spanning->fresh())->status->toBe(LeaveRequestStatus::Approved)->amount->toBe(2.0)
            ->and($spanning->fresh()?->ends_on->toDateString())->toBe('2026-11-23')
            ->and($past->fresh()?->status)->toBe(LeaveRequestStatus::Approved);
    });
});

it('completes finished leave and its approval instance (D11)', function () {
    $request = lvSubmitAs($this->team['user'], ['starts_on' => '2026-11-22']);
    lvApprove($request, $this->team['managerUser']);
    lvApprove($request, $this->team['hr']);

    $this->travelTo('2026-11-23 00:40:00');
    $this->artisan('leave:complete')->assertSuccessful();

    expect($request->fresh()?->status)->toBe(LeaveRequestStatus::Completed)
        ->and($request->approvalInstance()->firstOrFail()->status)->toBe(InstanceStatus::Completed);
});
