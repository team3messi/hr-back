<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC (Phase 10, Low). Target: tests/Security/Platform/. G-21 (Low): confidential notifications leak
 * names outside the app.
 *   (a) EmailNotification::toMail() never masks: the warning emails to HR / the Deputy carry ":employee" in the body
 *       ("A manager recommended a warning for <name>"), so the employee's name and the fact of the case sit in mailboxes,
 *       mail relays and phone lock screens.
 *   (b) QueueWebPush::SENSITIVE_PREFIXES = complaint_, warning_, performance.evaluation_ only: `contract_renewal.*` is
 *       pushed in clear, so the lock screen shows the name plus the HR recommendation or the decision.
 * Recipients are correct; only the text leaks.
 * SAFE behaviour: (a) the email copy of a confidential kind (at least warning_* sent to staff) carries a generic,
 * content-free subject and body (like push.confidential) with the button to open the app; the employee's name is in
 * neither. (b) contract_renewal.* kinds are treated as confidential for push (QueueWebPush::isSensitive() is true).
 * ASSUMPTION: the in-app notification keeps its full text (not asserted here).
 * Tagged tests FAIL today: (a) the name is in the mail body; (b) isSensitive('contract_renewal.…') is false.
 */

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Modules\Notifications\Listeners\QueueWebPush;
use Modules\Notifications\Notifications\EmailNotification;

require_once dirname(__DIR__, 2).'/Feature/Letters/LetterHelpers.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
});

it('G-21 (a): the warning email to HR does not name the employee', function () {
    Storage::fake('local');
    $u = ltrOrg();
    $u['E']->employee->forceFill(['full_name_ar' => 'سامر الخفي', 'full_name_en' => 'Samer Hidden'])->save();
    Notification::fake();

    ltrAs($u['M']);
    $this->post('/api/v1/warnings', [
        'employee_id' => $u['E']->employee_id,
        'incident_date' => '2026-11-20',
        'description' => 'Repeated lateness',
        'attachments' => [UploadedFile::fake()->createWithContent('evidence.pdf', "%PDF-1.4\nx\n%%EOF")],
    ], ['Accept' => 'application/json'])->assertCreated();

    $mails = Notification::sent($u['H'], EmailNotification::class);
    expect($mails)->not->toBeEmpty('setup: HR got no warning email');

    foreach ($mails as $notification) {
        $mail = $notification->toMail($u['H']);
        $text = $mail->subject.' '.implode(' ', array_map('strval', $mail->introLines));
        expect(str_contains($text, 'سامر الخفي') || str_contains($text, 'Samer Hidden'))
            ->toBeFalse('G-21: the warning email names the employee: '.$text);
    }
});

it('G-21 (b): contract-renewal notifications are confidential on the lock screen', function (string $kind) {
    expect(QueueWebPush::isSensitive($kind))->toBeTrue("G-21: {$kind} is pushed in clear");
})->with(['contract_renewal.opened', 'contract_renewal.recommended', 'contract_renewal.remind_inform', 'contract_renewal.inform_overdue']);

it('G-21 guard: warning kinds are already confidential for push', function () {
    expect(QueueWebPush::isSensitive('warning_recommended'))->toBeTrue()
        ->and(QueueWebPush::isSensitive('leave_request.approved'))->toBeFalse();
});
