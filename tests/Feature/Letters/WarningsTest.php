<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Documents\Models\DocumentType;
use Modules\Documents\Models\EmployeeDocument;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Letters\Actions\ArchiveLetterToEmployeeFile;
use Modules\Letters\Actions\Warnings\CloseWarningResponseWindows;
use Modules\Letters\Actions\Warnings\DecideWarning;
use Modules\Letters\Enums\WarningDecision;
use Modules\Letters\Models\Warning;
use Modules\Letters\Services\LetterDocuments;
use Modules\Organization\Models\Department;
use Modules\Shared\Models\AuditLog;

require_once __DIR__.'/LetterHelpers.php';

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo('2026-11-22 10:00:00'); // Sunday; Friday is the weekend
    $this->u = ltrOrg();
});

function ltrNotified(User $user, string $kind): bool
{
    return DB::table('notifications')->where('notifiable_id', $user->id)->where('type', $kind)->exists();
}

function ltrRecommend(array $u): string
{
    ltrAs($u['M']);

    return test()->post('/api/v1/warnings', [
        'employee_id' => $u['E']->employee_id,
        'incident_date' => '2026-11-20',
        'description' => 'تأخر متكرر عن الدوام دون عذر',
        'attachments' => [UploadedFile::fake()->createWithContent('evidence.pdf', "%PDF-1.4\nx\n%%EOF")],
    ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
}

it('runs the full G4 flow: recommend → record → respond → propose → approve → inform', function () {
    $id = ltrRecommend($this->u);
    expect(ltrNotified($this->u['H'], 'warning_recommended'))->toBeTrue()
        ->and(DB::table('request_attachments')->where('attachable_id', $id)->value('purpose'))->toBe('evidence');

    // Not visible to the employee before HR records it.
    ltrAs($this->u['E']);
    $this->getJson("/api/v1/warnings/{$id}")->assertNotFound();

    ltrAs($this->u['H']);
    $this->postJson("/api/v1/warnings/{$id}/record")->assertOk()
        ->assertJsonPath('data.status', 'recorded')
        ->assertJsonPath('data.response_due_on', '2026-11-25'); // Mon, Tue, Wed (3 working days)
    expect(ltrNotified($this->u['E'], 'warning_recorded'))->toBeTrue();

    ltrAs($this->u['E']);
    $this->getJson("/api/v1/warnings/{$id}")->assertOk()->assertJsonPath('data.view', 'employee')->assertJsonMissingPath('data.proposal_text');
    $this->post("/api/v1/warnings/{$id}/respond", ['response' => 'كان لدي ظرف طارئ', 'file' => UploadedFile::fake()->createWithContent('note.pdf', "%PDF-1.4\ny\n%%EOF")], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonPath('data.status', 'awaiting_proposal');
    $this->postJson("/api/v1/warnings/{$id}/respond", ['response' => 'again'])->assertUnprocessable();
    expect(ltrNotified($this->u['H'], 'warning_responded'))->toBeTrue();

    ltrAs($this->u['H']);
    $this->postJson("/api/v1/warnings/{$id}/propose", ['level' => 'final_warning', 'proposal_text' => 'تكرار المخالفة'])
        ->assertOk()->assertJsonPath('data.status', 'proposed');
    $this->postJson("/api/v1/warnings/{$id}/decide", ['decision' => 'approved'])->assertForbidden(); // HR can't decide
    expect(ltrNotified($this->u['A'], 'warning_proposed'))->toBeTrue();

    ltrAs($this->u['A']);
    $this->postJson("/api/v1/warnings/{$id}/decide", ['decision' => 'approved', 'note' => 'يعتمد'])
        ->assertOk()->assertJsonPath('data.status', 'approved')->assertJsonPath('data.number', 'WR-2026-0001');
    expect(Warning::query()->findOrFail($id)->body)->toContain(e('تأخر متكرر عن الدوام دون عذر'));

    // The employee doesn't see the decision until informed.
    ltrAs($this->u['E']);
    $this->getJson("/api/v1/warnings/{$id}")->assertJsonPath('data.decision', null)->assertJsonPath('data.number', null);
    $this->getJson("/api/v1/warnings/{$id}/pdf-link")->assertForbidden();

    ltrAs($this->u['H']);
    $this->postJson("/api/v1/warnings/{$id}/inform")->assertOk()->assertJsonPath('data.status', 'informed');

    $warning = Warning::query()->findOrFail($id);
    $document = EmployeeDocument::query()->findOrFail($warning->employee_document_id);
    expect(DocumentType::query()->findOrFail($document->document_type_id)->code)->toBe('warning')
        ->and(DocumentType::query()->findOrFail($document->document_type_id)->visible_to_manager)->toBeFalse()
        ->and(ltrNotified($this->u['E'], 'warning_informed'))->toBeTrue()
        ->and(ltrNotified($this->u['M'], 'warning_closed_for_recommender'))->toBeTrue();

    ltrAs($this->u['E']);
    $this->getJson("/api/v1/warnings/{$id}")->assertJsonPath('data.decision', 'approved')->assertJsonPath('data.final_level', 'final_warning');
    $url = $this->getJson("/api/v1/warnings/{$id}/pdf-link")->assertOk()->json('data.url');
    app('auth')->forgetGuards();
    expect($this->get($url)->assertOk()->getContent())->toStartWith('%PDF');
});

it('shows the recommending manager status + final level only', function () {
    $id = ltrRecommend($this->u);

    ltrAs($this->u['M']);
    $data = $this->getJson("/api/v1/warnings/{$id}")->assertOk()->json('data');
    expect(array_keys($data))->toBe(['id', 'abilities', 'view', 'employee_id', 'employee_name', 'status', 'final_level'])
        ->and($data['view'])->toBe('recommender');
    $this->getJson('/api/v1/warnings')->assertJsonCount(1, 'data')->assertJsonMissingPath('data.0.description');

    foreach (['record', 'propose', 'decide', 'inform'] as $step) {
        $this->postJson("/api/v1/warnings/{$id}/{$step}", [])->assertForbidden();
    }
    $this->getJson("/api/v1/warnings/{$id}/pdf-link")->assertForbidden();
});

it('hides a case from everyone else with 404', function (string $key) {
    $id = ltrRecommend($this->u);
    ltrAs($this->u[$key]);

    $this->getJson("/api/v1/warnings/{$id}")->assertNotFound();
    $this->postJson("/api/v1/warnings/{$id}/respond", [])->assertNotFound();
    $this->getJson('/api/v1/warnings')->assertJsonCount(0, 'data');
})->with(['colleague' => ['Q'], 'other manager' => ['OM'], 'ceo' => ['C'], 'employee before recording' => ['E']]);

it('lets a manager recommend only for their own subtree, and never for themselves', function () {
    ltrAs($this->u['OM']);
    $this->postJson('/api/v1/warnings', ['employee_id' => $this->u['E']->employee_id, 'incident_date' => '2026-11-20', 'description' => 'x'])->assertForbidden();

    ltrAs($this->u['E']); // not a manager
    $this->postJson('/api/v1/warnings', [])->assertForbidden();

    ltrAs($this->u['H']);
    $this->postJson('/api/v1/warnings', ['employee_id' => $this->u['H']->employee_id, 'incident_date' => '2026-11-20', 'description' => 'x'])
        ->assertUnprocessable()->assertJsonValidationErrors(['employee_id']);
});

it('records at once when HR starts the case', function () {
    ltrAs($this->u['H']);
    $this->postJson('/api/v1/warnings', ['employee_id' => $this->u['E']->employee_id, 'incident_date' => '2026-11-20', 'description' => 'مخالفة'])
        ->assertCreated()->assertJsonPath('data.status', 'recorded')->assertJsonPath('data.source', 'hr');
    expect(ltrNotified($this->u['E'], 'warning_recorded'))->toBeTrue();
});

it('closes the response window after 3 working days and lets HR proceed', function () {
    ltrAs($this->u['H']);
    $id = $this->postJson('/api/v1/warnings', ['employee_id' => $this->u['E']->employee_id, 'incident_date' => '2026-11-20', 'description' => 'x'])->json('data.id');

    $this->travelTo('2026-11-25 23:00:00'); // last day: still open
    expect(app(CloseWarningResponseWindows::class)->handle())->toBe(0);
    ltrAs($this->u['H']);
    $this->postJson("/api/v1/warnings/{$id}/propose", ['level' => 'note', 'proposal_text' => 'x'])->assertUnprocessable();

    $this->travelTo('2026-11-26 08:00:00');
    ltrAs($this->u['E']);
    $this->postJson("/api/v1/warnings/{$id}/respond", ['response' => 'late'])->assertUnprocessable();

    $this->artisan('warnings:response-deadlines')->assertSuccessful();
    expect(Warning::query()->findOrFail($id)->status->value)->toBe('awaiting_proposal')
        ->and(ltrNotified($this->u['H'], 'warning_window_closed'))->toBeTrue()
        ->and(app(CloseWarningResponseWindows::class)->handle())->toBe(0); // idempotent
});

it('closes a rejected case without a letter', function () {
    ltrAs($this->u['H']);
    $id = $this->postJson('/api/v1/warnings', ['employee_id' => $this->u['E']->employee_id, 'incident_date' => '2026-11-20', 'description' => 'x'])->json('data.id');
    $this->travelTo('2026-11-26 08:00:00');
    ltrAs($this->u['H']);
    $this->postJson("/api/v1/warnings/{$id}/propose", ['level' => 'note', 'proposal_text' => 'x'])->assertOk();

    ltrAs($this->u['A']);
    $this->postJson("/api/v1/warnings/{$id}/decide", ['decision' => 'rejected'])->assertUnprocessable()->assertJsonValidationErrors(['note']);
    $this->postJson("/api/v1/warnings/{$id}/decide", ['decision' => 'rejected', 'note' => 'غير كافٍ'])->assertOk()->assertJsonPath('data.number', null);

    ltrAs($this->u['H']);
    $this->postJson("/api/v1/warnings/{$id}/inform")->assertOk();
    expect(Warning::query()->findOrFail($id)->employee_document_id)->toBeNull();
    $this->getJson("/api/v1/warnings/{$id}/pdf-link")->assertUnprocessable();
});

it('never lets a decider act on their own case', function () {
    ltrAs($this->u['H']);
    $id = $this->postJson('/api/v1/warnings', ['employee_id' => $this->u['A']->employee_id, 'incident_date' => '2026-11-20', 'description' => 'x'])->json('data.id');
    $this->travelTo('2026-11-26 08:00:00');
    ltrAs($this->u['H']);
    $this->postJson("/api/v1/warnings/{$id}/propose", ['level' => 'note', 'proposal_text' => 'x'])->assertOk();

    ltrAs($this->u['A']);
    $this->postJson("/api/v1/warnings/{$id}/decide", ['decision' => 'approved'])->assertForbidden(); // the subject only has the employee view
    $this->getJson("/api/v1/warnings/{$id}")->assertJsonPath('data.view', 'employee');
});

it('validates the case and requires authentication', function () {
    $this->getJson('/api/v1/warnings')->assertUnauthorized();
    ltrAs($this->u['H']);
    $this->postJson('/api/v1/warnings', ['incident_date' => '2030-01-01'])->assertUnprocessable()
        ->assertJsonValidationErrors(['employee_id', 'incident_date', 'description']);
});

it('gives HR or Administration staff the EMPLOYEE view of a case about themselves, and no actions on it', function () {
    $office = Department::query()->findOrFail($this->u['H']->employee->department_id);
    $officeManager = ltrUser($office);
    $office->update(['manager_employee_id' => $officeManager->employee_id]);
    $otherHr = ltrUser($office, Role::Hr);

    // Recommended by the office manager: the subject (an HR user) doesn't see it yet.
    ltrAs($officeManager);
    $id = $this->post('/api/v1/warnings', [
        'employee_id' => $this->u['H']->employee_id, 'incident_date' => '2026-11-20', 'description' => 'x',
        'attachments' => [UploadedFile::fake()->createWithContent('e.pdf', "%PDF-1.4\nx\n%%EOF")],
    ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');

    ltrAs($this->u['H']);
    $this->getJson("/api/v1/warnings/{$id}")->assertNotFound();
    $this->getJson('/api/v1/warnings')->assertJsonMissing(['id' => $id]);
    $this->postJson("/api/v1/warnings/{$id}/record")->assertNotFound();

    ltrAs($otherHr);
    $this->postJson("/api/v1/warnings/{$id}/record")->assertOk();
    $this->travelTo('2026-11-26 08:00:00');
    ltrAs($otherHr);
    $this->postJson("/api/v1/warnings/{$id}/propose", ['level' => 'warning', 'proposal_text' => 'SECRET PROPOSAL'])->assertOk();

    ltrAs($this->u['H']);
    $body = $this->getJson("/api/v1/warnings/{$id}")->assertOk()->assertJsonPath('data.view', 'employee')->assertJsonPath('data.status', 'under_review')->json();
    expect(json_encode($body))->not->toContain('SECRET PROPOSAL');
    foreach (['record', 'propose', 'inform'] as $step) {
        $this->postJson("/api/v1/warnings/{$id}/{$step}", [])->assertForbidden();
    }
    expect(Warning::query()->findOrFail($id)->attachmentsVisibleTo($this->u['H']))->toBeFalse()
        ->and(Warning::query()->findOrFail($id)->attachmentsVisibleTo($otherHr))->toBeTrue();
});

it('reveals the decision to the employee and the recommender only once HR informs', function () {
    $id = ltrRecommend($this->u);
    ltrAs($this->u['H']);
    $this->postJson("/api/v1/warnings/{$id}/record")->assertOk();
    $this->travelTo('2026-11-26 08:00:00');
    ltrAs($this->u['H']);
    $this->postJson("/api/v1/warnings/{$id}/propose", ['level' => 'note', 'proposal_text' => 'x'])->assertOk();
    ltrAs($this->u['A']);
    $this->postJson("/api/v1/warnings/{$id}/decide", ['decision' => 'approved'])->assertOk();

    foreach (['E', 'M'] as $key) {
        ltrAs($this->u[$key]);
        $this->getJson("/api/v1/warnings/{$id}")->assertJsonPath('data.status', 'under_review')->assertJsonPath('data.final_level', null);
        $this->getJson('/api/v1/warnings?status=approved')->assertOk()->assertJsonCount(1, 'data'); // the filter is ignored: no probing
    }

    ltrAs($this->u['H']);
    $this->postJson("/api/v1/warnings/{$id}/inform")->assertOk();

    foreach (['E', 'M'] as $key) {
        ltrAs($this->u[$key]);
        $this->getJson("/api/v1/warnings/{$id}")->assertJsonPath('data.status', 'informed')->assertJsonPath('data.final_level', 'note');
    }
});

it('checks the manager\'s subtree before validation', function () {
    ltrAs($this->u['OM']);
    $this->postJson('/api/v1/warnings', ['employee_id' => $this->u['E']->employee_id])->assertForbidden();   // incomplete payload: still 403
    $this->postJson('/api/v1/warnings', ['employee_id' => (string) Str::uuid7()])->assertForbidden();         // unknown id: 403, not 422
});

it('removes an archived PDF when the surrounding transaction rolls back', function () {
    $typeId = app(LetterDocuments::class)->typeId('warning');

    try {
        DB::transaction(function () use ($typeId) {
            app(ArchiveLetterToEmployeeFile::class)->handle($this->u['E']->employee, $typeId, 'T', "%PDF-1.4\n%%EOF", null);

            throw new RuntimeException('later failure');
        });
    } catch (RuntimeException) {
    }

    expect(Storage::disk('local')->allFiles('employee-documents'))->toBe([]);
});

it('lets HR dismiss a manager\'s recommendation with a reason; only the manager is told, the employee never sees it', function () {
    $id = ltrRecommend($this->u);
    DB::table('notifications')->delete();

    ltrAs($this->u['H']);
    $this->postJson("/api/v1/warnings/{$id}/dismiss", [])->assertUnprocessable()->assertJsonValidationErrors(['reason']);
    $this->postJson("/api/v1/warnings/{$id}/dismiss", ['reason' => 'الأدلة غير كافية'])
        ->assertOk()
        ->assertJsonPath('data.status', 'dismissed')
        ->assertJsonPath('data.dismiss_reason', 'الأدلة غير كافية')
        ->assertJsonPath('data.dismissed_by_user_id', $this->u['H']->id);

    // The manager is notified and sees the status + reason only.
    expect(ltrNotified($this->u['M'], 'warning_dismissed'))->toBeTrue();
    ltrAs($this->u['M']);
    $data = $this->getJson("/api/v1/warnings/{$id}")->assertOk()->json('data');
    expect($data['status'])->toBe('dismissed')->and($data['dismiss_reason'])->toBe('الأدلة غير كافية')->and($data)->not->toHaveKey('description');

    // The employee: no notification, no case.
    expect(DB::table('notifications')->where('notifiable_id', $this->u['E']->id)->count())->toBe(0);
    ltrAs($this->u['E']);
    $this->getJson("/api/v1/warnings/{$id}")->assertNotFound();
    $this->getJson('/api/v1/warnings')->assertJsonCount(0, 'data');

    // Closed for good.
    ltrAs($this->u['H']);
    foreach (['record', 'dismiss'] as $step) {
        $this->postJson("/api/v1/warnings/{$id}/{$step}", ['reason' => 'x'])->assertUnprocessable();
    }
});

it('only dismisses a manager recommendation that is not recorded yet, never an HR case or one about oneself', function () {
    // Already recorded.
    $recorded = ltrRecommend($this->u);
    ltrAs($this->u['H']);
    $this->postJson("/api/v1/warnings/{$recorded}/record")->assertOk();
    $this->postJson("/api/v1/warnings/{$recorded}/dismiss", ['reason' => 'x'])->assertUnprocessable();

    // HR-started (recorded at once, and not a recommendation anyway).
    $hrCase = $this->postJson('/api/v1/warnings', ['employee_id' => $this->u['Q']->employee_id, 'incident_date' => '2026-11-20', 'description' => 'x'])->json('data.id');
    $this->postJson("/api/v1/warnings/{$hrCase}/dismiss", ['reason' => 'x'])->assertUnprocessable();

    // Not HR: forbidden (the recommender), hidden (others).
    $fresh = ltrRecommend($this->u);
    ltrAs($this->u['M']);
    $this->postJson("/api/v1/warnings/{$fresh}/dismiss", ['reason' => 'x'])->assertForbidden();
    ltrAs($this->u['A']);
    $this->postJson("/api/v1/warnings/{$fresh}/dismiss", ['reason' => 'x'])->assertForbidden();
});

it('never lets HR dismiss a recommendation about themselves', function () {
    $office = Department::query()->findOrFail($this->u['H']->employee->department_id);
    $officeManager = ltrUser($office);
    $office->update(['manager_employee_id' => $officeManager->employee_id]);

    ltrAs($officeManager);
    $id = $this->postJson('/api/v1/warnings', ['employee_id' => $this->u['H']->employee_id, 'incident_date' => '2026-11-20', 'description' => 'x'])->json('data.id');

    ltrAs($this->u['H']);
    $this->postJson("/api/v1/warnings/{$id}/dismiss", ['reason' => 'x'])->assertNotFound(); // the subject doesn't even see it yet
});

it('refuses every later step on a dismissed case and keeps the reason out of the audit log', function () {
    $id = ltrRecommend($this->u);
    ltrAs($this->u['H']);
    $this->postJson("/api/v1/warnings/{$id}/dismiss", ['reason' => 'سبب سري'])->assertOk();

    $this->postJson("/api/v1/warnings/{$id}/propose", ['level' => 'note', 'proposal_text' => 'x'])->assertUnprocessable();
    $this->postJson("/api/v1/warnings/{$id}/inform")->assertUnprocessable();
    ltrAs($this->u['A']);
    $this->postJson("/api/v1/warnings/{$id}/decide", ['decision' => 'approved'])->assertUnprocessable();
    $this->getJson("/api/v1/warnings/{$id}")->assertOk()->assertJsonPath('data.view', 'full')->assertJsonPath('data.status', 'dismissed');

    expect(json_encode(AuditLog::query()->where('subject_id', $id)->pluck('new_values')))->not->toContain('سبب سري');
});

/** An HR-started case about $subject, proposed by HR after the response window. */
function ltrProposedAbout(array $u, string $subject): string
{
    ltrAs($u['H']);
    $id = test()->postJson('/api/v1/warnings', ['employee_id' => $u[$subject]->employee_id, 'incident_date' => '2026-11-20', 'description' => 'SECRET INCIDENT TEXT'])
        ->assertCreated()->json('data.id');
    test()->travelTo('2026-11-26 08:00:00');
    ltrAs($u['H']);
    test()->postJson("/api/v1/warnings/{$id}/propose", ['level' => 'warning', 'proposal_text' => 'x'])->assertOk();

    return $id;
}

describe('who decides (owner decision): the decider is never the subject; HR never decides', function () {
    it('lets the Deputy CEO decide an ordinary case, never HR (even holding warnings.decide)', function () {
        $id = ltrProposedAbout($this->u, 'E');

        $this->u['H']->givePermissionTo('warnings.decide');
        ltrAs($this->u['H']->fresh());
        $this->postJson("/api/v1/warnings/{$id}/decide", ['decision' => 'approved'])->assertForbidden();

        ltrAs($this->u['C']); // the CEO isn't the decider of ordinary cases
        $this->postJson("/api/v1/warnings/{$id}/decide", ['decision' => 'approved'])->assertNotFound();

        ltrAs($this->u['A']);
        $this->postJson("/api/v1/warnings/{$id}/decide", ['decision' => 'approved'])->assertOk();
    });

    it('a case about the CEO: the Deputy CEO decides, the CEO never', function () {
        $id = ltrProposedAbout($this->u, 'C');

        ltrAs($this->u['C']);
        $this->postJson("/api/v1/warnings/{$id}/decide", ['decision' => 'approved'])->assertForbidden(); // sees it as the employee

        ltrAs($this->u['A']);
        $this->postJson("/api/v1/warnings/{$id}/decide", ['decision' => 'approved'])->assertOk();
    });

    it('a case about the Deputy CEO: the CEO decides (and is told of the proposal), the Deputy never', function () {
        $id = ltrProposedAbout($this->u, 'A');
        expect(ltrNotified($this->u['C'], 'warning_proposed'))->toBeTrue();

        ltrAs($this->u['A']);
        $this->postJson("/api/v1/warnings/{$id}/decide", ['decision' => 'approved'])->assertForbidden();
        expect(fn () => app(DecideWarning::class)->handle(Warning::query()->findOrFail($id), $this->u['A'], WarningDecision::Approved, null))
            ->toThrow(AuthorizationException::class);

        ltrAs($this->u['C']);
        $this->getJson("/api/v1/warnings/{$id}")->assertOk()->assertJsonPath('data.view', 'full');
        $this->postJson("/api/v1/warnings/{$id}/decide", ['decision' => 'rejected', 'note' => 'غير كافٍ'])->assertOk()->assertJsonPath('data.status', 'rejected');
    });

    it('audits every decision (actor, case, decision) without the incident text', function () {
        $id = ltrProposedAbout($this->u, 'E');
        ltrAs($this->u['A']);
        $this->postJson("/api/v1/warnings/{$id}/decide", ['decision' => 'approved', 'note' => 'SECRET NOTE'])->assertOk();

        $entry = AuditLog::query()->where('subject_id', $id)->where('action', 'updated')
            ->get()->first(fn ($e) => ($e->new_values['decision'] ?? null) === 'approved');

        expect($entry)->not->toBeNull()
            ->and($entry->actor_user_id)->toBe($this->u['A']->id)
            ->and(json_encode(AuditLog::query()->where('subject_id', $id)->get()))->not->toContain('SECRET INCIDENT TEXT')
            ->and(json_encode(AuditLog::query()->where('subject_id', $id)->get()))->not->toContain('SECRET NOTE');
    });
});

describe('archive into the employee file (PDF §6)', function () {
    it('archives the case record (response + decision) for a REJECTED case too, and the response file', function () {
        $id = ltrRecommend($this->u);
        ltrAs($this->u['H']);
        $this->postJson("/api/v1/warnings/{$id}/record")->assertOk();
        ltrAs($this->u['E']);
        $this->post("/api/v1/warnings/{$id}/respond", ['response' => 'ردّي', 'file' => UploadedFile::fake()->createWithContent('r.pdf', "%PDF-1.4\nr\n%%EOF")], ['Accept' => 'application/json'])->assertOk();
        ltrAs($this->u['H']);
        $this->postJson("/api/v1/warnings/{$id}/propose", ['level' => 'note', 'proposal_text' => 'x'])->assertOk();
        ltrAs($this->u['A']);
        $this->postJson("/api/v1/warnings/{$id}/decide", ['decision' => 'rejected', 'note' => 'لا يستحق'])->assertOk();
        ltrAs($this->u['H']);
        $this->postJson("/api/v1/warnings/{$id}/inform")->assertOk();

        $typeId = DocumentType::query()->where('code', 'warning')->value('id');
        $documents = EmployeeDocument::query()->where('employee_id', $this->u['E']->employee_id)->where('document_type_id', $typeId)->get();

        expect($documents)->toHaveCount(2) // the case record PDF + the copied response file
            ->and($documents->pluck('title')->filter()->first())->toContain('سجل قضية إنذار')
            ->and(Warning::query()->findOrFail($id)->employee_document_id)->toBeNull(); // no warning letter for a rejection
    });

    it('archives the warning letter AND the case record for an approved case', function () {
        $id = ltrProposedAbout($this->u, 'E');
        ltrAs($this->u['A']);
        $this->postJson("/api/v1/warnings/{$id}/decide", ['decision' => 'approved'])->assertOk();
        ltrAs($this->u['H']);
        $this->postJson("/api/v1/warnings/{$id}/inform")->assertOk();

        $typeId = DocumentType::query()->where('code', 'warning')->value('id');
        expect(EmployeeDocument::query()->where('employee_id', $this->u['E']->employee_id)->where('document_type_id', $typeId)->count())->toBe(2)
            ->and(Warning::query()->findOrFail($id)->employee_document_id)->not->toBeNull();
    });
});

it('names the employee in the request language', function () {
    $this->u['E']->employee->update(['full_name_ar' => 'سارة علي', 'full_name_en' => 'Sara Ali']);
    $id = ltrRecommend($this->u);

    ltrAs($this->u['H']);
    $this->withHeader('Accept-Language', 'en')->getJson("/api/v1/warnings/{$id}")->assertOk()->assertJsonPath('data.employee_name', 'Sara Ali');
    $this->withHeader('Accept-Language', 'ar')->getJson('/api/v1/warnings')->assertOk()->assertJsonPath('data.0.employee_name', 'سارة علي');
});
