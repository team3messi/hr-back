<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Documents\Models\DocumentType;
use Modules\Documents\Models\EmployeeDocument;
use Modules\Letters\Actions\IssueThankYouLetter;
use Modules\Letters\Models\ThankYouLetter;
use Modules\Organization\Models\Department;

require_once __DIR__.'/LetterHelpers.php';

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo('2026-11-22 10:00:00');
    $this->u = ltrOrg();
});

function ltrDraft(array $u, string $by = 'H'): string
{
    ltrAs($u[$by]);

    return test()->postJson('/api/v1/thank-you-letters', [
        'employee_id' => $u['E']->employee_id,
        'subject' => 'شكر وتقدير',
        'reason' => 'إنجاز مشروع التحول الرقمي',
    ])->assertCreated()->json('data.id');
}

it('lets Administration or the CEO draft from the active template', function (string $by) {
    $id = ltrDraft($this->u, $by);
    $letter = ThankYouLetter::query()->findOrFail($id);

    expect($letter->status->value)->toBe('draft')
        ->and($letter->number)->toBeNull()
        ->and($letter->body)->toContain('إنجاز مشروع التحول الرقمي')
        ->and($letter->body)->toContain(e($this->u['E']->employee->full_name_ar));
})->with(['hr' => ['H'], 'ceo' => ['C']]);

it('never lets the Deputy CEO, a manager or an employee draft (V10: HR or the CEO)', function (string $key) {
    ltrAs($this->u[$key]);
    $this->postJson('/api/v1/thank-you-letters', [])->assertForbidden();
})->with(['deputy_ceo' => ['A'], 'manager' => ['M'], 'employee' => ['E']]);

it('issues on the CEO approval: TL number, frozen text, archived PDF visible to managers, employee notified', function () {
    $id = ltrDraft($this->u);

    ltrAs($this->u['H']);
    $this->postJson("/api/v1/thank-you-letters/{$id}/approve")->assertForbidden(); // HR drafts, the CEO approves
    $this->patchJson("/api/v1/thank-you-letters/{$id}", ['body' => "نص معدل\nسطر ثانٍ"])->assertOk()->assertJsonPath('data.body', "نص معدل<br>\nسطر ثانٍ");

    ltrAs($this->u['C']);
    $this->postJson("/api/v1/thank-you-letters/{$id}/approve")
        ->assertOk()
        ->assertJsonPath('data.status', 'issued')
        ->assertJsonPath('data.number', 'TL-2026-0001');

    $letter = ThankYouLetter::query()->findOrFail($id);
    $document = EmployeeDocument::query()->findOrFail($letter->employee_document_id);

    expect($document->employee_id)->toBe($this->u['E']->employee_id)
        ->and(DocumentType::query()->findOrFail($document->document_type_id)->code)->toBe('thank_you_letter')
        ->and(Storage::disk('local')->get($document->file_path))->toStartWith('%PDF')
        ->and(DB::table('notifications')->where('notifiable_id', $this->u['E']->id)->where('type', 'thank_you_issued')->exists())->toBeTrue();

    // Frozen: no edit, no second issue.
    ltrAs($this->u['H']);
    $this->patchJson("/api/v1/thank-you-letters/{$id}", ['subject' => 'x'])->assertUnprocessable();
    ltrAs($this->u['C']);
    $this->postJson("/api/v1/thank-you-letters/{$id}/approve")->assertUnprocessable();

    // Numbers continue per year.
    $second = ltrDraft($this->u);
    ltrAs($this->u['C']);
    $this->postJson("/api/v1/thank-you-letters/{$second}/approve")->assertJsonPath('data.number', 'TL-2026-0002');
});

it('lets the employee see and acknowledge an issued letter once; the manager sees title + date only', function () {
    $id = ltrDraft($this->u);

    // A draft is invisible to the employee and the manager.
    foreach (['E', 'M'] as $key) {
        ltrAs($this->u[$key]);
        $this->getJson("/api/v1/thank-you-letters/{$id}")->assertNotFound();
    }

    ltrAs($this->u['C']);
    $this->postJson("/api/v1/thank-you-letters/{$id}/approve")->assertOk();

    ltrAs($this->u['M']);
    $summary = $this->getJson("/api/v1/thank-you-letters/{$id}")->assertOk()->assertJsonPath('data.is_full_view', false)->json('data');
    expect($summary)->not->toHaveKeys(['body', 'number', 'status'])
        ->and(array_keys($summary))->toBe(['id', 'abilities', 'view', 'employee_id', 'employee_name', 'subject', 'issued_at', 'is_full_view']);
    $this->getJson('/api/v1/thank-you-letters')->assertOk()->assertJsonCount(1, 'data')->assertJsonMissingPath('data.0.body');
    $this->getJson("/api/v1/thank-you-letters/{$id}/pdf-link")->assertForbidden();
    $this->postJson("/api/v1/thank-you-letters/{$id}/acknowledge")->assertForbidden();

    // Another department's manager and a colleague: nothing.
    foreach (['OM', 'Q'] as $key) {
        ltrAs($this->u[$key]);
        $this->getJson("/api/v1/thank-you-letters/{$id}")->assertNotFound();
        $this->getJson('/api/v1/thank-you-letters')->assertJsonCount(0, 'data');
    }

    ltrAs($this->u['E']);
    $this->getJson("/api/v1/thank-you-letters/{$id}")->assertOk()->assertJsonPath('data.is_full_view', true)->assertJsonPath('data.view', 'full')->assertJsonPath('data.number', 'TL-2026-0001');
    $this->postJson("/api/v1/thank-you-letters/{$id}/acknowledge")->assertOk()->assertJsonPath('data.acknowledged_at', now()->toIso8601String());
    $this->postJson("/api/v1/thank-you-letters/{$id}/acknowledge")->assertUnprocessable();
});

it('serves the PDF through a 5-minute signed link that re-checks access', function () {
    $id = ltrDraft($this->u);
    ltrAs($this->u['C']);
    $this->postJson("/api/v1/thank-you-letters/{$id}/approve")->assertOk();

    ltrAs($this->u['E']);
    $url = $this->getJson("/api/v1/thank-you-letters/{$id}/pdf-link")->assertOk()->json('data.url');
    app('auth')->forgetGuards();
    $response = $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($response->getContent())->toStartWith('%PDF');

    $this->travel(6)->minutes();
    $this->get($url)->assertForbidden();

    $forged = URL::temporarySignedRoute('letters.pdf', now()->addMinutes(5), ['type' => 'thank-you', 'id' => $id, 'by' => $this->u['Q']->id]);
    $this->get($forged)->assertNotFound();
});

it('stores a signed copy once issued and files it in the employee documents', function () {
    $id = ltrDraft($this->u);
    $file = UploadedFile::fake()->createWithContent('signed.pdf', "%PDF-1.4\nsigned\n%%EOF");

    ltrAs($this->u['H']);
    $this->post("/api/v1/thank-you-letters/{$id}/signed-copy", ['file' => $file], ['Accept' => 'application/json'])->assertUnprocessable();

    ltrAs($this->u['C']);
    $this->postJson("/api/v1/thank-you-letters/{$id}/approve")->assertOk();

    ltrAs($this->u['H']);
    $data = $this->post("/api/v1/thank-you-letters/{$id}/signed-copy", ['file' => $file], ['Accept' => 'application/json'])->assertCreated()->json('data');

    expect(DB::table('request_attachments')->where('id', $data['attachment_id'])->value('purpose'))->toBe('signed_copy')
        ->and(EmployeeDocument::query()->whereKey($data['employee_document_id'])->value('employee_id'))->toBe($this->u['E']->employee_id);
    $this->getJson("/api/v1/thank-you-letters/{$id}")->assertJsonPath('data.signed_copy_attachment_ids', [$data['attachment_id']]);

    ltrAs($this->u['E']);
    $this->post("/api/v1/thank-you-letters/{$id}/signed-copy", ['file' => $file], ['Accept' => 'application/json'])->assertForbidden();
});

it('cancels a draft, and validates input', function () {
    $id = ltrDraft($this->u);
    ltrAs($this->u['H']);
    $this->postJson("/api/v1/thank-you-letters/{$id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
    ltrAs($this->u['C']);
    $this->postJson("/api/v1/thank-you-letters/{$id}/approve")->assertUnprocessable();

    ltrAs($this->u['H']);
    $this->postJson('/api/v1/thank-you-letters', ['employee_id' => 'nope'])->assertUnprocessable()->assertJsonValidationErrors(['employee_id', 'subject', 'reason']);
    $this->getJson('/api/v1/thank-you-letters/'.Str::uuid7())->assertNotFound();
});

it('requires authentication', function () {
    $this->getJson('/api/v1/thank-you-letters')->assertUnauthorized();
});

it('never lets anyone draft (or edit) a thank-you letter for themselves', function (string $by) {
    ltrAs($this->u[$by]);

    $this->postJson('/api/v1/thank-you-letters', ['employee_id' => $this->u[$by]->employee_id, 'subject' => 'x', 'reason' => 'x'])->assertForbidden();
    $this->postJson('/api/v1/thank-you-letters', ['employee_id' => $this->u[$by]->employee_id])->assertForbidden(); // before validation
})->with(['hr' => ['H'], 'ceo' => ['C']]);

it('sends a letter TO the CEO to the Deputy CEO for approval (V10); the CEO never approves or sees their own draft', function () {
    $owner = $this->u['A']; // the Deputy CEO

    ltrAs($this->u['H']);
    $id = $this->postJson('/api/v1/thank-you-letters', ['employee_id' => $this->u['C']->employee_id, 'subject' => 'شكر', 'reason' => 'قيادة متميزة'])
        ->assertCreated()->json('data.id');

    // The CEO (the recipient) sees nothing before issue and can't approve or edit it.
    ltrAs($this->u['C']);
    $this->getJson("/api/v1/thank-you-letters/{$id}")->assertNotFound();
    $this->postJson("/api/v1/thank-you-letters/{$id}/approve")->assertNotFound();
    $this->getJson('/api/v1/thank-you-letters')->assertJsonMissing(['id' => $id]);
    expect(fn () => app(IssueThankYouLetter::class)->handle(ThankYouLetter::query()->findOrFail($id), $this->u['C']))
        ->toThrow(AuthorizationException::class);

    // The Deputy CEO sees the draft and issues it.
    ltrAs($owner);
    $this->getJson('/api/v1/thank-you-letters')->assertOk()->assertJsonPath('data.0.id', $id);
    $this->getJson("/api/v1/thank-you-letters/{$id}")->assertOk()->assertJsonPath('data.status', 'draft');
    $this->postJson("/api/v1/thank-you-letters/{$id}/approve")->assertOk()->assertJsonPath('data.status', 'issued')->assertJsonPath('data.approved_by_user_id', $owner->id);

    ltrAs($this->u['C']);
    $this->getJson("/api/v1/thank-you-letters/{$id}")->assertOk()->assertJsonPath('data.is_full_view', true);
    $this->postJson("/api/v1/thank-you-letters/{$id}/acknowledge")->assertOk();
});

it('keeps the Deputy CEO out of letters to anyone but the CEO', function () {
    $owner = $this->u['A'];
    $id = ltrDraft($this->u);

    ltrAs($owner);
    $this->getJson("/api/v1/thank-you-letters/{$id}")->assertNotFound();
    $this->postJson("/api/v1/thank-you-letters/{$id}/approve")->assertNotFound();
    $this->getJson('/api/v1/thank-you-letters')->assertJsonCount(0, 'data');
});

it('names the employee in the request language', function () {
    $this->u['E']->employee->update(['full_name_ar' => 'سارة علي', 'full_name_en' => 'Sara Ali']);
    ltrAs($this->u['H']);
    $id = $this->postJson('/api/v1/thank-you-letters', ['employee_id' => $this->u['E']->employee_id, 'subject' => 'Thanks', 'reason' => 'the audit'])->assertCreated()->json('data.id');

    $this->withHeader('Accept-Language', 'en')->getJson("/api/v1/thank-you-letters/{$id}")->assertOk()->assertJsonPath('data.employee_name', 'Sara Ali');
    $this->withHeader('Accept-Language', 'ar')->getJson('/api/v1/thank-you-letters')->assertOk()->assertJsonPath('data.0.employee_name', 'سارة علي');
});
