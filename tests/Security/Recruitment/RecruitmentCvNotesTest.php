<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (the decisions REC-R4, REC-R3, REC-R9 + §6 tests, FULL tier, security review, 2026-11-23). Target: tests/Security/Recruitment/.
 * Written from the plan only (not from the implementation). Picks: RecruitmentSupport.php.
 * - REC-R4: the CV is a PDF ONLY (content-checked: a DOCX, an image or a disguised file → 422), ≤ 10 MB, uploaded by HR,
 * on the private disk, served ONLY through a 5-minute signed link bound to the requester and re-checked at open
 * (a head who loses the department, or anyone else, cannot open it); attachment + nosniff + no-store;
 * - OWNER (REC-R7 vs append-only audit): candidate audit rows hold who / what / which fields, NEVER values or note text,
 * for anyone (HR reads notes in the app only);
 * - REC-R9: the hiring head is told "new candidate" and "interview scheduled", HR "interview notes added"; the notices never
 * carry the CV, phone, email or note text (push generic, in-app the candidate name at most).
 * Tagged: fails today (no recruitment).
 */

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Modules\Identity\Models\User;

require_once __DIR__.'/RecruitmentSupport.php';

function rvUpload(User $u, string $id, UploadedFile $file): TestResponse
{
    rcAs($u);

    return test()->withHeaders(['Accept' => 'application/json'])->post("/api/v1/candidates/{$id}/cv", ['cv' => $file]);
}

function rvPdf(): UploadedFile
{
    return UploadedFile::fake()->createWithContent('cv.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
}

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    Storage::fake('local');
    Storage::fake('public');
    $this->travelTo('2026-11-23 10:00:00');
    $this->w = rcWorld();
    $this->cand = rcCandidate($this->w->hr, $this->w->it->id, ['phone' => '07809998877', 'email' => 'rcprivate@example.test']);
});

it('RECRUIT (REC-R4): the CV is a real PDF ≤ 10 MB, uploaded by HR only, stored privately', function () {
    $docx = UploadedFile::fake()->createWithContent('cv.docx', "PK\x03\x04[Content_Types].xml word/document.xml");
    foreach (['a DOCX' => $docx, 'a PNG' => UploadedFile::fake()->image('cv.png'), 'a disguised text' => UploadedFile::fake()->createWithContent('cv.pdf', '<script>alert(1)</script>'),
        'an 11 MB PDF' => UploadedFile::fake()->create('cv.pdf', 11 * 1024, 'application/pdf')] as $what => $file) {
        expect(rvUpload($this->w->hr, $this->cand, $file)->status())->toBe(422, "R4: {$what} is accepted as a CV");
    }
    foreach (['itManager', 'ceo', 'employee'] as $who) {
        expect(rvUpload($this->w->{$who}, $this->cand, rvPdf())->status())->toBeIn([403, 404], "R4: {$who} uploaded a CV");
    }
    expect(rvUpload($this->w->hr, $this->cand, rvPdf())->status())->toBeIn([200, 201]);
    expect(Storage::disk('local')->allFiles())->not->toBeEmpty()->and(Storage::disk('public')->allFiles())->toBe([], 'R4: the CV is on the public disk');
});

it('RECRUIT (REC-R4): the CV link is signed, bound and re-checked: a head moved out of the department, and outsiders, cannot open it', function () {
    rvUpload($this->w->hr, $this->cand, rvPdf())->assertSuccessful();
    foreach (['gmManager', 'ceo', 'employee', 'sysadmin'] as $who) {
        expect(rcCall($this->w->{$who}, 'GET', "/api/v1/candidates/{$this->cand}/cv-link")->status())->toBe(404, "R4: {$who} got a CV link");
    }
    $url = (string) rcCall($this->w->itManager, 'GET', "/api/v1/candidates/{$this->cand}/cv-link")->assertOk()->json('data.url');
    app('auth')->forgetGuards();
    $file = test()->get($url);
    expect($file->status())->toBe(200)
        ->and((string) $file->headers->get('Content-Disposition'))->toContain('attachment')
        ->and((string) $file->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and((string) $file->headers->get('Cache-Control'))->toContain('no-store');
    $this->w->it->update(['manager_employee_id' => $this->w->colleague->employee_id]); // the head loses the department
    app('auth')->forgetGuards();
    expect(test()->get($url)->status())->toBeIn([403, 404], 'R4: a head who lost the department still opens the CV');
});

it('RECRUIT (owner, REC-R7 vs append-only audit): candidate audit rows record who / what / which fields, never values or note text, for anyone', function () {
    rcCall($this->w->hr, 'PATCH', "/api/v1/candidates/{$this->cand}", ['phone' => '07801230000'])->assertOk();
    rcNote($this->w->hr, $this->cand, 'general', 'RCAUDITNOTE confidential impression')->assertCreated();
    $rows = DB::table('audit_logs')->where('actor_user_id', $this->w->hr->id)->get();
    expect($rows)->not->toBeEmpty('RECRUIT: the candidate changes are not audited');
    $blob = (string) json_encode($rows->all(), JSON_UNESCAPED_UNICODE);
    foreach (['RCAUDITNOTE', '07801230000', '07809998877', 'rcprivate@example.test'] as $needle) {
        expect(str_contains($blob, $needle))->toBeFalse("RECRUIT: an audit row stores {$needle}");
    }
    foreach (['hr' => $this->w->hr, 'sysadmin' => $this->w->sysadmin] as $who => $u) {
        rcAs($u);
        expect(str_contains((string) test()->getJson('/api/v1/audit-logs?per_page=100')->assertOk()->getContent(), 'RCAUDITNOTE'))->toBeFalse("RECRUIT: {$who} reads note text in the audit log");
    }
});

it('RECRUIT (REC-R9): the head is told of the new candidate and the interview, HR of interview notes; no notice carries contact data, the CV or note text', function () {
    rvUpload($this->w->hr, $this->cand, rvPdf())->assertSuccessful();
    rcStage($this->w->hr, $this->cand, 'interview', ['interview_at' => '2026-11-26 10:00'])->assertOk();
    rcNote($this->w->itManager, $this->cand, 'interview', 'RCNOTETEXT strong candidate')->assertCreated();
    $head = (string) json_encode(DB::table('notifications')->where('notifiable_id', $this->w->itManager->id)->get()->all(), JSON_UNESCAPED_UNICODE);
    $hr = (string) json_encode(DB::table('notifications')->where('notifiable_id', $this->w->hr->id)->get()->all(), JSON_UNESCAPED_UNICODE);
    expect(str_contains($head, 'recruitment_candidate_new'))->toBeTrue('R9: the head is not told of the new candidate')
        ->and(str_contains($head, 'recruitment_interview_scheduled'))->toBeTrue('R9: the head is not told of the interview')
        ->and(str_contains($hr, 'recruitment_notes_added'))->toBeTrue('R9: HR is not told of the interview notes');
    foreach (['07809998877', 'rcprivate@example.test', 'RCNOTETEXT', '.pdf'] as $needle) {
        expect(str_contains($head.$hr, $needle))->toBeFalse("R9: a notice carries {$needle}");
    }
    expect(DB::table('notifications')->where('notifiable_id', $this->w->gmManager->id)->where('data', 'like', '%recruitment%')->exists())->toBeFalse('R1: the parent head is notified');
});

it('RECRUIT (probe): the CV file route checks the signature BEFORE the candidate exists (no existence oracle)', function () {
    rvUpload($this->w->hr, $this->cand, rvPdf())->assertSuccessful();
    $url = (string) rcCall($this->w->hr, 'GET', "/api/v1/candidates/{$this->cand}/cv-link")->assertOk()->json('data.url');
    $path = (string) parse_url($url, PHP_URL_PATH);
    expect(str_contains($path, $this->cand))->toBeTrue('setup: the signed CV path does not carry the candidate id');
    app('auth')->forgetGuards();
    $existing = test()->get($path)->status();                                                   // unsigned, a real candidate
    $unknown = test()->get(str_replace($this->cand, (string) str()->uuid7(), $path))->status(); // unsigned, an unknown id
    expect($existing)->toBe($unknown, "PROBE: an unsigned request answers {$existing} for a real candidate and {$unknown} for an unknown id")
        ->and($existing)->toBeIn([401, 403]);
    $tampered = test()->get($url.'x')->status();
    expect($tampered)->toBeIn([401, 403], 'PROBE: a tampered signature opens the CV');
});
