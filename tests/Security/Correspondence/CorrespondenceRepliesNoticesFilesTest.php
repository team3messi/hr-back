<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (PHASE_11_PLAN §0.5 CO5, CO6, CO7 + the lead's pins, FULL tier, auditor 2, 2026-11-23).
 * Target: tests/Security/Correspondence/. Written from the plan only (no worker code). Picks: CorrespondenceSupport.php.
 *  - CO5: an outgoing letter's `in_reply_to` key is present ({id, number, direction}) only for a viewer who sees the
 *    referenced letter; the reverse list (`replies`) shows only replies the viewer sees;
 *  - CO6: assignment notices for a CONFIDENTIAL letter are generic (no subject, counterparty, reference); reminders
 *    (`correspondence:remind`: 1 working day before the due date to assignees; overdue to HR daily) never reach a
 *    person the letter concerns, and stay generic for confidential letters;
 *  - CO7: PDF / JPG / PNG by content, ≤ 10 MB, ≤ 10 per letter; signed 5-minute links re-checked at open (an unassigned
 *    person's or a concerned person's link fails); a closed letter takes no attachment.
 * Tagged: fails today (no correspondence).
 */

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Modules\Identity\Models\User;

require_once __DIR__.'/CorrespondenceSupport.php';

function cfAttach(User $u, string $id, UploadedFile $file): TestResponse
{
    coAs($u);

    return test()->withHeaders(['Accept' => 'application/json'])->post("/api/v1/correspondence/{$id}/attachments", ['file' => $file]);
}

function cfPdf(string $name = 'scan.pdf'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
}

function cfNotices(User $u): string
{
    return (string) json_encode(DB::table('notifications')->where('notifiable_id', $u->id)->get()->all(), JSON_UNESCAPED_UNICODE);
}

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    Storage::fake('local');
    $this->travelTo('2026-11-23 10:00:00'); // Monday
    $this->w = coWorld();
});

it('CORR (CO5): in_reply_to is present only for a viewer who sees the referenced letter; replies list only visible ones', function () {
    [$in, $inNo] = coRegister($this->w->hr);
    coAssign($this->w->hr, $in, [$this->w->employee])->assertOk();
    [$out] = coRegister($this->w->hr, ['direction' => 'outgoing', 'in_reply_to_id' => $in]);
    coAssign($this->w->hr, $out, [$this->w->colleague])->assertOk();

    $forColleague = (array) coCall($this->w->colleague, 'GET', "/api/v1/correspondence/{$out}")->assertOk()->json('data');
    expect(array_key_exists('in_reply_to', $forColleague))->toBeFalse('CO5: in_reply_to shown to someone who does not see the incoming letter')
        ->and(str_contains((string) json_encode($forColleague), $inNo))->toBeFalse();
    $forHr = (array) coCall($this->w->hr, 'GET', "/api/v1/correspondence/{$out}")->assertOk()->json('data');
    expect($forHr['in_reply_to']['id'] ?? null)->toBe($in)->and($forHr['in_reply_to']['number'] ?? null)->toBe($inNo);

    $inForEmployee = (array) coCall($this->w->employee, 'GET', "/api/v1/correspondence/{$in}")->assertOk()->json('data');
    expect(in_array($out, collect($inForEmployee['replies'] ?? [])->pluck('id')->all(), true))->toBeFalse('CO5: a reply the viewer does not see is listed')
        ->and(in_array($out, collect(coCall($this->w->hr, 'GET', "/api/v1/correspondence/{$in}")->json('data.replies') ?? [])->pluck('id')->all(), true))->toBeTrue('CO5: HR does not see the reply in the list');
});

it('CORR (CO6): a confidential assignment notice is generic; reminders and overdue notices never reach a concerned person', function () {
    [$conf] = coRegister($this->w->hr, ['is_confidential' => true, 'subject' => 'CONOTICESUBJ', 'counterparty' => 'CONOTICEPARTY', 'external_reference' => 'CONOTICEREF',
        'due_on' => '2026-11-24', 'concerns' => [$this->w->admin->employee_id]]);
    coAssign($this->w->hr, $conf, [$this->w->employee])->assertOk();
    $notices = cfNotices($this->w->employee);
    expect(str_contains($notices, 'correspondence_assigned'))->toBeTrue('CO6: the assignee is not notified');
    foreach (['CONOTICESUBJ', 'CONOTICEPARTY', 'CONOTICEREF'] as $needle) {
        expect(str_contains($notices, $needle))->toBeFalse("CO6: the confidential notice carries {$needle}");
    }
    Artisan::call('correspondence:remind'); // the day before the due date
    expect(str_contains(cfNotices($this->w->employee), 'CONOTICESUBJ'))->toBeFalse('CO6: the reminder carries the subject');

    $this->travelTo('2026-11-26 10:00:00'); // overdue
    Artisan::call('correspondence:remind');
    expect(DB::table('notifications')->where('notifiable_id', $this->w->hr->id)->where('data', 'like', '%'.$conf.'%')->exists())->toBeTrue('CO6: HR is not told of the overdue letter')
        ->and(DB::table('notifications')->where('notifiable_id', $this->w->admin->id)->where('data', 'like', '%'.$conf.'%')->exists())->toBeFalse('CO6: the concerned HR member is told of the letter')
        ->and(str_contains(cfNotices($this->w->hr), 'CONOTICESUBJ'))->toBeFalse('CO6: the overdue notice carries the subject');
});

it('CORR (CO7): PDF / JPG / PNG by content, ≤ 10 MB, ≤ 10 per letter; a closed letter takes none', function () {
    [$id] = coRegister($this->w->hr);
    coAssign($this->w->hr, $id, [$this->w->employee])->assertOk();
    expect(cfAttach($this->w->employee, $id, cfPdf())->status())->toBeIn([200, 201], 'CO7: the assignee cannot attach a PDF');
    expect(cfAttach($this->w->employee, $id, UploadedFile::fake()->createWithContent('x.pdf', '<?php echo 1;'))->status())->toBe(422, 'CO7: a disguised file is accepted')
        ->and(cfAttach($this->w->employee, $id, UploadedFile::fake()->create('big.pdf', 10241, 'application/pdf'))->status())->toBe(422, 'CO7: a file over 10 MB is accepted')
        ->and(cfAttach($this->w->colleague, $id, cfPdf())->status())->toBe(404, 'CO7: an outsider attached a file');
    foreach (range(2, 10) as $n) {
        cfAttach($this->w->hr, $id, cfPdf("s{$n}.pdf"))->assertSuccessful();
    }
    expect(cfAttach($this->w->hr, $id, cfPdf('s11.pdf'))->status())->toBe(422, 'CO7: an 11th attachment is accepted');
    coCall($this->w->employee, 'POST', "/api/v1/correspondence/{$id}/status", ['status' => 'in_progress'])->assertOk();
    coCall($this->w->employee, 'POST', "/api/v1/correspondence/{$id}/status", ['status' => 'closed'])->assertOk();
    expect(cfAttach($this->w->hr, $id, cfPdf('late.pdf'))->status())->toBeIn([403, 409, 422], 'LEAD PIN: a closed letter took an attachment')
        ->and(DB::table('correspondence_attachments')->where('correspondence_id', $id)->count())->toBe(10);
});

it('CORR (CO7): signed links are re-checked at open: an unassigned person\'s link fails; a concerned person gets no link', function () {
    [$id] = coRegister($this->w->hr, ['is_confidential' => true, 'concerns' => [$this->w->admin->employee_id]]);
    coAssign($this->w->hr, $id, [$this->w->employee])->assertOk();
    $attachment = (string) cfAttach($this->w->hr, $id, cfPdf())->json('data.id');
    $url = (string) coCall($this->w->employee, 'GET', "/api/v1/correspondence/{$id}/attachments/{$attachment}/link")->assertOk()->json('data.url');
    coCall($this->w->hr, 'POST', "/api/v1/correspondence/{$id}/unassign", ['user_ids' => [$this->w->employee->id]])->assertOk();
    app('auth')->forgetGuards();
    expect(test()->get($url)->status())->toBeIn([403, 404], 'CO7: an unassigned person\'s link still opens the file');
    expect(coCall($this->w->admin, 'GET', "/api/v1/correspondence/{$id}/attachments/{$attachment}/link")->status())->toBe(404, 'C4: a concerned HR member got a link');
    $hrLink = (string) coCall($this->w->hr, 'GET', "/api/v1/correspondence/{$id}/attachments/{$attachment}/link")->assertOk()->json('data.url');
    app('auth')->forgetGuards();
    $file = test()->get($hrLink)->assertOk(); // a streamed download: assert through the TestResponse
    expect((string) $file->headers->get('Cache-Control'))->toContain('no-store');
});
