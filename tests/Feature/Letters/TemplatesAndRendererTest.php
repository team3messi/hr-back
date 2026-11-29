<?php

declare(strict_types=1);

use Illuminate\Validation\ValidationException;
use Modules\Letters\Contracts\LetterRenderer;
use Modules\Letters\Contracts\RenderedLetter;
use Modules\Letters\Enums\LetterKind;
use Modules\Letters\Models\LetterTemplate;
use Modules\Shared\Models\AuditLog;
use Modules\Shared\Services\Settings;

require_once __DIR__.'/LetterHelpers.php';

beforeEach(function () {
    $this->travelTo('2026-11-22 10:00:00');
    $this->u = ltrOrg();
});

it('seeds one active template per kind', function () {
    foreach (LetterKind::cases() as $kind) {
        expect(LetterTemplate::query()->where('kind', $kind)->where('is_active', true)->count())->toBe(1, $kind->value);
    }
});

it('lets HR create a template, keeps one active per kind and audits it', function () {
    ltrAs($this->u['H']);
    $old = LetterTemplate::query()->where('kind', LetterKind::ThankYou)->where('is_active', true)->sole();

    $id = $this->postJson('/api/v1/letter-templates', [
        'kind' => 'thank_you',
        'name_ar' => 'كتاب شكر جديد',
        'body_ar' => "السيد {{employee_name}}\nشكراً لـ {{reason}} — رقم {{number}}",
    ])->assertCreated()
        ->assertJsonPath('data.is_active', true)
        ->assertJsonPath('data.placeholders', LetterKind::ThankYou->placeholders())
        ->json('data.id');

    expect($old->refresh()->is_active)->toBeFalse()
        ->and(LetterTemplate::query()->where('kind', LetterKind::ThankYou)->where('is_active', true)->sole()->id)->toBe($id)
        ->and(AuditLog::query()->where('subject_id', $id)->exists())->toBeTrue();

    $this->patchJson("/api/v1/letter-templates/{$id}", ['name_ar' => 'معدّل', 'kind' => 'warning'])
        ->assertUnprocessable()->assertJsonValidationErrors(['kind']);
    $this->patchJson("/api/v1/letter-templates/{$id}", ['name_ar' => 'معدّل'])->assertOk()->assertJsonPath('data.name_ar', 'معدّل');
    $this->getJson('/api/v1/letter-templates?kind=thank_you')->assertOk()->assertJsonCount(2, 'data');
});

it('rejects placeholders the kind does not know', function () {
    ltrAs($this->u['H']);

    $this->postJson('/api/v1/letter-templates', ['kind' => 'thank_you', 'name_ar' => 'x', 'body_ar' => '{{incident_description}} {{reason}}'])
        ->assertUnprocessable()->assertJsonValidationErrors(['body_ar']);
});

it('keeps templates to letters.templates.manage, before validation', function (string $key) {
    ltrAs($this->u[$key]);

    $this->getJson('/api/v1/letter-templates')->assertForbidden();
    $this->postJson('/api/v1/letter-templates', [])->assertForbidden();
})->with(['employee' => ['E'], 'manager' => ['M'], 'deputy_ceo' => ['A'], 'ceo' => ['C']]);

it('fills placeholders escaped, keeps number/date for the PDF and refuses an inactive kind', function () {
    LetterTemplate::query()->where('kind', LetterKind::ThankYou)->update(['is_active' => false]);
    LetterTemplate::query()->create(['kind' => LetterKind::ThankYou, 'name_ar' => 'شكر', 'body_ar' => "{{employee_name}}\n{{reason}} {{number}} {{incident_description}}", 'is_active' => true]);

    $letter = app(LetterRenderer::class)->render(LetterKind::ThankYou, [
        'employee_name' => '<b>أحمد</b>',
        'reason' => 'جهود "مميزة" & متواصلة',
        'incident_description' => 'not for this kind',
    ]);

    expect($letter->bodyHtml)->toBe('&lt;b&gt;أحمد&lt;/b&gt;<br>'."\n".'جهود &quot;مميزة&quot; &amp; متواصلة {{number}} ')
        ->and($letter->title)->toBe('شكر');

    LetterTemplate::query()->where('kind', LetterKind::Warning)->update(['is_active' => false]);
    expect(fn () => app(LetterRenderer::class)->render(LetterKind::Warning, []))->toThrow(ValidationException::class);
});

it('produces an Arabic PDF with a font that has every Arabic glyph, watermarked as a draft without a number', function () {
    $letter = new RenderedLetter(LetterKind::ThankYou, null, 'كتاب شكر', 'السيد علي — رقم {{number}} بتاريخ {{date}}');

    $issued = app(LetterRenderer::class)->pdf($letter, 'TL-2026-0001', now());
    $draft = app(LetterRenderer::class)->pdf($letter);

    expect($issued)->toStartWith('%PDF')
        ->and($issued)->toContain('Tajawal') // the default print font (bundled, shaped for Arabic)
        ->and($issued)->not->toContain('XB Riyaz')
        ->and(strlen($draft))->toBeGreaterThan(1000)
        ->and($draft)->not->toBe($issued);

    // The font is a setting: another bundled Arabic font changes the embedded one.
    app(Settings::class)->set('print_font_family', 'dejavusans');
    expect(app(LetterRenderer::class)->pdf($letter, 'TL-2026-0001', now()))->toContain('DejaVuSans');
});
