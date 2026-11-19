<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Complaints\Actions\Attachments\UploadComplaintAttachment;
use Modules\Complaints\Actions\CloseComplaint;
use Modules\Complaints\Actions\RaiseComplaintLevel;
use Modules\Complaints\Enums\ComplaintAccessAction;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Enums\MessageAudience;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Models\ComplaintAccessLog;
use Modules\Complaints\Models\ComplaintAttachment;

require_once __DIR__.'/../Matrix/MatrixDataset.php';
require_once __DIR__.'/../Matrix/MatrixHelpers.php';

beforeEach(function () {
    Storage::fake('local');
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->travelTo('2026-11-22 10:00:00');
    $this->org = cmxOrg();
    $this->u = $this->org['users'];
    $this->complaint = cmxScenario($this->org, 'C', 'open');
});

function cmxPdf(string $name = 'evidence.pdf', string $contents = "%PDF-1.4\nsecret evidence\n%%EOF"): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, $contents);
}

it('stores the file encrypted on disk and the name encrypted in the database', function () {
    cmxActingAs($this->u['P']);
    $this->post("/api/v1/complaints/{$this->complaint->id}/attachments", ['file' => cmxPdf()], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.original_name', 'evidence.pdf')
        ->assertJsonPath('data.audience', 'shared')
        ->assertJsonPath('data.uploaded_by_role', 'complainant');

    $attachment = ComplaintAttachment::query()->sole();
    $stored = Storage::disk('local')->get($attachment->path);

    expect($stored)->not->toContain('secret evidence')
        ->and($attachment->path)->not->toContain('evidence')
        ->and(DB::table('complaint_attachments')->value('original_name'))->not->toContain('evidence');
});

it('downloads through a 5-minute signed link that re-checks access and logs the download', function () {
    cmxActingAs($this->u['P']);
    $attachmentId = $this->post("/api/v1/complaints/{$this->complaint->id}/attachments", ['file' => cmxPdf()], ['Accept' => 'application/json'])->json('data.id');

    cmxActingAs($this->u['H1']);
    $link = $this->getJson("/api/v1/complaints/{$this->complaint->id}/attachments/{$attachmentId}/download")->assertOk();
    $url = $link->json('data.url');

    app('auth')->forgetGuards();
    $response = $this->get($url)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($response->getContent())->toContain('secret evidence')
        ->and(ComplaintAccessLog::query()->where('action', ComplaintAccessAction::AttachmentDownloaded)->where('user_id', $this->u['H1']->id)->exists())->toBeTrue();

    // Expired after 5 minutes.
    $this->travel(6)->minutes();
    $this->get($url)->assertForbidden();
});

it('closes the signed link when the downloader loses access before using it (e.g. a raise)', function () {
    cmxActingAs($this->u['P']);
    $attachmentId = $this->post("/api/v1/complaints/{$this->complaint->id}/attachments", ['file' => cmxPdf()], ['Accept' => 'application/json'])->json('data.id');

    cmxActingAs($this->u['H1']);
    $url = $this->getJson("/api/v1/complaints/{$this->complaint->id}/attachments/{$attachmentId}/download")->json('data.url');

    app(RaiseComplaintLevel::class)->handle($this->complaint->refresh(), $this->u['P'], ComplaintLevel::VeryConfidential);

    $this->get($url)->assertNotFound();
});

it('keeps internal attachments away from the complainant', function () {
    cmxActingAs($this->u['H1']);
    $internal = $this->post("/api/v1/complaints/{$this->complaint->id}/attachments", ['file' => cmxPdf('notes.pdf'), 'audience' => 'internal'], ['Accept' => 'application/json'])
        ->assertCreated()->json('data.id');

    cmxActingAs($this->u['P']);
    $this->getJson("/api/v1/complaints/{$this->complaint->id}/attachments")->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/api/v1/complaints/{$this->complaint->id}/attachments/{$internal}/download")->assertNotFound();
    $this->post("/api/v1/complaints/{$this->complaint->id}/attachments", ['file' => cmxPdf(), 'audience' => 'internal'], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors(['audience']);
});

it('validates the upload and refuses uploads after closing', function () {
    cmxActingAs($this->u['P']);
    $id = $this->complaint->id;
    $this->post("/api/v1/complaints/{$id}/attachments", [], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors(['file']);
    $this->post("/api/v1/complaints/{$id}/attachments", ['file' => UploadedFile::fake()->create('x.exe', 10)], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors(['file']);
    $this->post("/api/v1/complaints/{$id}/attachments", ['file' => UploadedFile::fake()->create('big.pdf', 10_241, 'application/pdf')], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors(['file']);

    $closed = cmxScenario($this->org, 'C', 'closed');
    $this->post("/api/v1/complaints/{$closed->id}/attachments", ['file' => cmxPdf()], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonPath('errors.file.0', __('complaints.interaction.closed'));
});

it('answers 404 to everyone else, before validation', function (string $key) {
    cmxActingAs($this->u[$key]);
    $this->post("/api/v1/complaints/{$this->complaint->id}/attachments", [], ['Accept' => 'application/json'])->assertNotFound();
    $this->getJson("/api/v1/complaints/{$this->complaint->id}/attachments")->assertNotFound();
})->with(['accused colleague' => ['X'], 'manager' => ['M1'], 'ceo' => ['CEO'], 'system_admin' => ['SA']]);

it('refuses a forged or foreign download link', function () {
    cmxActingAs($this->u['P']);
    $attachmentId = $this->post("/api/v1/complaints/{$this->complaint->id}/attachments", ['file' => cmxPdf()], ['Accept' => 'application/json'])->json('data.id');

    // Unsigned.
    $this->get("/api/v1/complaint-attachments/{$attachmentId}/file?by={$this->u['P']->id}")->assertForbidden();

    // A valid signature for a user who can't see the complaint.
    $url = URL::temporarySignedRoute('complaints.attachments.file', now()->addMinutes(5), ['attachment' => $attachmentId, 'by' => $this->u['X']->id]);
    $this->get($url)->assertNotFound();

    // Another complaint's attachment through this complaint's link endpoint.
    $other = cmxScenario($this->org, 'C', 'open');
    $this->getJson("/api/v1/complaints/{$other->id}/attachments/{$attachmentId}/download")->assertNotFound();
});

it('re-checks under the lock: a stale copy can\'t upload after a concurrent close', function () {
    $stale = cmxScenario($this->org, 'C', 'open');
    app(CloseComplaint::class)->handle($stale->replicate()->setRawAttributes($stale->getAttributes(), true), $this->u['A1'], 'Closed meanwhile');

    expect(fn () => app(UploadComplaintAttachment::class)
        ->handle($stale, $this->u['P'], ViewerRole::Complainant, cmxPdf(), MessageAudience::Shared, null))
        ->toThrow(ValidationException::class)
        ->and(ComplaintAttachment::query()->where('complaint_id', $stale->id)->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles("complaint-attachments/{$stale->id}"))->toBe([]); // the stored file is removed
});
