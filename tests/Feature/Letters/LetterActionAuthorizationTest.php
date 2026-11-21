<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Letters\Enums\WarningStatus;
use Modules\Letters\Models\LetterTemplate;
use Modules\Letters\Models\ThankYouLetter;
use Modules\Letters\Models\Warning;

require_once __DIR__.'/LetterHelpers.php';

/*
| Letter actions: anyone who may not see the letter / case → 404 (also an unknown id), a viewer who may not do the
| action → 403, both before validation; nothing changes. Users (LetterHelpers::ltrOrg): M manager of E and Q,
| OM another department's manager, H hr, A administration, C ceo.
*/

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo('2026-11-22 10:00:00');
    $this->u = ltrOrg();
    $this->unknown = '019a0000-0000-7000-8000-000000000000';
});

function pdfUpload(): UploadedFile
{
    return UploadedFile::fake()->createWithContent('signed.pdf', "%PDF-1.4\nsigned\n%%EOF");
}

/** A warning case recommended by M about E and moved to $until through the API. */
function warningAt(array $u, WarningStatus $until): string
{
    ltrAs($u['M']);
    $id = test()->postJson('/api/v1/warnings', ['employee_id' => $u['E']->employee_id, 'incident_date' => '2026-11-20', 'description' => 'تأخر متكرر'])
        ->assertCreated()->json('data.id');

    $steps = [
        [WarningStatus::Recorded, 'H', 'record', []],
        [WarningStatus::AwaitingProposal, 'E', 'respond', ['response' => 'عذر']],
        [WarningStatus::Proposed, 'H', 'propose', ['level' => 'warning', 'proposal_text' => 'إنذار']],
        [WarningStatus::Approved, 'A', 'decide', ['decision' => 'approved']],
        [WarningStatus::Informed, 'H', 'inform', []],
    ];

    foreach ($steps as [$status, $who, $action, $body]) {
        ltrAs($u[$who]);
        test()->postJson("/api/v1/warnings/{$id}/{$action}", $body)->assertOk();

        if ($status === $until) {
            break;
        }
    }

    return $id;
}

describe('warnings', function () {
    it('lets only HR propose (403 for the employee, the recommender and Administration; 404 for strangers)', function () {
        $id = warningAt($this->u, WarningStatus::AwaitingProposal);

        foreach (['E', 'M', 'A'] as $who) {
            ltrAs($this->u[$who]);
            $this->postJson("/api/v1/warnings/{$id}/propose", [])->assertForbidden();
        }

        foreach (['Q', 'OM', 'C'] as $who) {
            ltrAs($this->u[$who]);
            $this->postJson("/api/v1/warnings/{$id}/propose", [])->assertNotFound();
            $this->postJson("/api/v1/warnings/{$this->unknown}/propose", [])->assertNotFound();
        }

        ltrAs($this->u['H']);
        $this->postJson("/api/v1/warnings/{$id}/propose", [])->assertUnprocessable()->assertJsonValidationErrors(['level', 'proposal_text']);
        expect(Warning::query()->findOrFail($id)->status)->toBe(WarningStatus::AwaitingProposal);
    });

    it('lets only HR inform (403 for the employee, the recommender and Administration; 404 for strangers)', function () {
        $id = warningAt($this->u, WarningStatus::Approved);

        foreach (['E', 'M', 'A'] as $who) {
            ltrAs($this->u[$who]);
            $this->postJson("/api/v1/warnings/{$id}/inform")->assertForbidden();
        }

        foreach (['Q', 'OM', 'C'] as $who) {
            ltrAs($this->u[$who]);
            $this->postJson("/api/v1/warnings/{$id}/inform")->assertNotFound();
        }

        expect(Warning::query()->findOrFail($id)->informed_at)->toBeNull();
    });

    it('takes the signed copy from HR only, once the approved warning was informed', function () {
        $approved = warningAt($this->u, WarningStatus::Approved);
        ltrAs($this->u['H']);
        $this->post("/api/v1/warnings/{$approved}/signed-copy", ['file' => pdfUpload()], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('file'); // not informed yet

        $id = warningAt($this->u, WarningStatus::Informed);

        foreach (['E', 'M', 'A'] as $who) {
            ltrAs($this->u[$who]);
            $this->post("/api/v1/warnings/{$id}/signed-copy", [], ['Accept' => 'application/json'])->assertForbidden();
        }

        foreach (['Q', 'OM', 'C'] as $who) {
            ltrAs($this->u[$who]);
            $this->post("/api/v1/warnings/{$id}/signed-copy", [], ['Accept' => 'application/json'])->assertNotFound();
        }

        ltrAs($this->u['H']);
        $this->post("/api/v1/warnings/{$id}/signed-copy", [], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->post("/api/v1/warnings/{$id}/signed-copy", ['file' => pdfUpload()], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonStructure(['data' => ['attachment_id', 'employee_document_id']]);
    });
});

describe('thank-you letters', function () {
    beforeEach(function () {
        ltrAs($this->u['A']);
        $this->letter = $this->postJson('/api/v1/thank-you-letters', ['employee_id' => $this->u['E']->employee_id, 'subject' => 'شكر', 'reason' => 'إنجاز'])
            ->assertCreated()->json('data.id');
    });

    it('lets only a drafter edit or cancel a draft (403 for HR; 404 for those who may not see it)', function (string $action) {
        $call = fn () => $action === 'update'
            ? $this->patchJson("/api/v1/thank-you-letters/{$this->letter}", ['subject' => ''])
            : $this->postJson("/api/v1/thank-you-letters/{$this->letter}/cancel");

        ltrAs($this->u['H']);
        $call()->assertForbidden();

        foreach (['E', 'M', 'Q', 'OM'] as $who) { // a draft is invisible to the employee and their manager
            ltrAs($this->u[$who]);
            $call()->assertNotFound();
        }

        ltrAs($this->u['A']);
        $this->patchJson("/api/v1/thank-you-letters/{$this->unknown}", [])->assertNotFound();
        expect(ThankYouLetter::query()->findOrFail($this->letter)->status->value)->toBe('draft');
    })->with(['update', 'cancel']);

    it('validates the edit and refuses to edit or cancel once cancelled', function () {
        ltrAs($this->u['A']);
        $this->patchJson("/api/v1/thank-you-letters/{$this->letter}", ['subject' => str_repeat('x', 300)])->assertUnprocessable()->assertJsonValidationErrors('subject');
        $this->patchJson("/api/v1/thank-you-letters/{$this->letter}", ['subject' => 'شكر وتقدير'])->assertOk()->assertJsonPath('data.subject', 'شكر وتقدير');

        $this->postJson("/api/v1/thank-you-letters/{$this->letter}/cancel")->assertOk();
        $this->patchJson("/api/v1/thank-you-letters/{$this->letter}", ['subject' => 'again'])->assertUnprocessable();
        $this->postJson("/api/v1/thank-you-letters/{$this->letter}/cancel")->assertUnprocessable();
    });
});

describe('letter templates', function () {
    it('lets only letters.templates.manage edit a template, before validation; the kind is fixed', function () {
        $template = LetterTemplate::query()->firstOrFail();

        foreach (['E', 'M', 'A', 'C'] as $who) {
            ltrAs($this->u[$who]);
            $this->patchJson("/api/v1/letter-templates/{$template->id}", ['body_ar' => ''])->assertForbidden();
        }

        ltrAs($this->u['H']);
        $this->patchJson("/api/v1/letter-templates/{$template->id}", ['kind' => 'warning'])->assertUnprocessable()->assertJsonValidationErrors('kind');
        $this->patchJson("/api/v1/letter-templates/{$template->id}", ['body_ar' => '{{not_a_placeholder}}'])->assertUnprocessable()->assertJsonValidationErrors('body_ar');
        $this->patchJson("/api/v1/letter-templates/{$this->unknown}", ['name_ar' => 'x'])->assertNotFound();
        $this->patchJson("/api/v1/letter-templates/{$template->id}", ['name_ar' => 'قالب معدل'])->assertOk()->assertJsonPath('data.name_ar', 'قالب معدل');
    });
});
