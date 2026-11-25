<?php

declare(strict_types=1);

/*
 * Recruitment (decisions R1–R9, Q1–Q8, owner Q3 b): edge cases around the security specs.
 */

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Notifications\Listeners\QueueWebPush;
use Modules\Organization\Models\JobTitle;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

require_once dirname(__DIR__, 2).'/Security/Recruitment/RecruitmentSupport.php';

function rtCv(string $id, string $content = "%PDF-1.4\n%%EOF\n"): void
{
    rcAs(test()->w->hr);
    test()->withHeaders(['Accept' => 'application/json'])->post("/api/v1/candidates/{$id}/cv", ['cv' => UploadedFile::fake()->createWithContent('cv.pdf', $content)])->assertSuccessful();
}

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo('2026-11-23 10:00:00');
    $this->w = rcWorld();
    $this->title = JobTitle::factory()->create();
    $this->cand = rcCandidate($this->w->hr, $this->w->it->id, ['full_name' => 'RTNAME مرشح', 'phone' => '07801230000', 'email' => 'rtmail@example.test', 'job_title_id' => $this->title->id]);
});

it('Q1: only the agreed stage moves; rejected is final; an interview needs a future date', function () {
    expect(rcStage($this->w->hr, $this->cand, 'accepted')->status())->toBe(422)
        ->and(rcStage($this->w->hr, $this->cand, 'interview', ['interview_at' => '2026-11-20 10:00'])->status())->toBe(422)
        ->and(rcStage($this->w->hr, $this->cand, 'interview')->status())->toBe(422)
        ->and(rcStage($this->w->hr, $this->cand, 'new')->status())->toBe(422);
    rcStage($this->w->hr, $this->cand, 'interview', ['interview_at' => '2026-11-25 10:00'])->assertOk();
    rcStage($this->w->hr, $this->cand, 'interview', ['interview_at' => '2026-11-27 10:00'])->assertOk(); // rescheduled
    rcStage($this->w->hr, $this->cand, 'rejected', ['rejection_reason' => 'withdrew'])->assertOk();
    expect(rcStage($this->w->hr, $this->cand, 'interview', ['interview_at' => '2026-11-28 10:00'])->status())->toBe(422)
        ->and(DB::table('candidate_stage_events')->where('candidate_id', $this->cand)->count())->toBe(4);
});

it('Q5: the head never gets phone, email or the rejection note; HR searches contacts, the head only names', function () {
    rcStage($this->w->hr, $this->cand, 'rejected', ['rejection_reason' => 'other', 'rejection_note' => 'RTREJECT'])->assertOk();
    $head = rcCall($this->w->itManager, 'GET', "/api/v1/candidates/{$this->cand}")->assertOk();
    expect($head->json('data'))->not->toHaveKeys(['phone', 'email', 'rejection_note'])
        ->and($head->json('data.abilities.change_stage'))->toBeFalse()
        ->and(rcCall($this->w->hr, 'GET', "/api/v1/candidates/{$this->cand}")->json('data.rejection_note'))->toBe('RTREJECT');
    expect(rcList($this->w->hr, ['q' => '0780123']))->toContain($this->cand)
        ->and(rcList($this->w->itManager, ['q' => '0780123']))->not->toContain($this->cand)
        ->and(rcList($this->w->itManager, ['q' => 'RTNAME']))->toContain($this->cand);
});

it('Q3 b: candidate audit rows name the fields, never a personal value or a note text', function () {
    rcCall($this->w->hr, 'PATCH', "/api/v1/candidates/{$this->cand}", ['phone' => '07809990000', 'source' => 'referral'])->assertOk();
    rcNote($this->w->hr, $this->cand, 'general', 'RTNOTEBODY')->assertCreated();
    rtCv($this->cand);
    rcStage($this->w->hr, $this->cand, 'rejected', ['rejection_reason' => 'other', 'rejection_note' => 'RTREJECTNOTE'])->assertOk();
    $rows = DB::table('audit_logs')->where('subject_id', $this->cand)->orWhereIn('subject_id', DB::table('candidate_notes')->pluck('id'))->get();
    $blob = (string) json_encode($rows->all(), JSON_UNESCAPED_UNICODE);
    foreach (['RTNAME', '07801230000', '07809990000', 'rtmail@example.test', 'RTNOTEBODY', 'RTREJECTNOTE', 'cv.pdf', 'recruitment/cv'] as $needle) {
        expect(str_contains($blob, $needle))->toBeFalse("the audit log holds {$needle}");
    }
    $update = $rows->first(fn ($r): bool => $r->action === 'updated');
    expect(json_decode((string) $update->meta, true)['fields'])->toContain('phone')->toContain('source')
        ->and(json_decode((string) $update->new_values, true))->toBe(['source' => 'referral'])
        ->and($rows->pluck('action')->all())->toContain('candidate.note_added')->toContain('candidate.cv_uploaded')->toContain('candidate.stage_changed');
});

it('a new CV replaces the old file; the CV is served as cv.pdf', function () {
    rtCv($this->cand);
    $first = Storage::disk('local')->allFiles();
    rtCv($this->cand, "%PDF-1.7\nsecond\n%%EOF\n");
    $second = Storage::disk('local')->allFiles();
    expect($first)->toHaveCount(1)->and($second)->toHaveCount(1)->and($second)->not->toBe($first);
    $url = (string) rcCall($this->w->hr, 'GET', "/api/v1/candidates/{$this->cand}/cv-link")->assertOk()->json('data.url');
    app('auth')->forgetGuards();
    $file = $this->get($url)->assertOk();
    expect((string) $file->headers->get('Content-Disposition'))->toContain('cv.pdf')->not->toContain('RTNAME');
});

it('R6: the conversion pre-fills the name, department, phone and job title; it needs the employee-creation right too', function () {
    rcStage($this->w->hr, $this->cand, 'interview', ['interview_at' => '2026-11-25 10:00'])->assertOk();
    rcStage($this->w->hr, $this->cand, 'accepted')->assertOk();
    $recruiterOnly = CoreWorld::user($this->w->ops);
    $recruiterOnly->givePermissionTo('recruitment.manage');
    $body = ['employee_number' => 'RT-1', 'hire_date' => '2026-12-01', 'employment_type' => 'permanent', 'email' => 'rt1@example.test', 'gender' => 'female'];
    expect(rcCall($recruiterOnly, 'POST', "/api/v1/candidates/{$this->cand}/convert", $body)->status())->toBe(403);
    $r = rcCall($this->w->hr, 'POST', "/api/v1/candidates/{$this->cand}/convert", $body)->assertCreated();
    expect((string) $r->headers->get('Cache-Control'))->toContain('no-store');
    $employee = DB::table('employees')->where('id', $r->json('data.employee_id'))->first();
    expect([$employee->full_name_ar, $employee->department_id, $employee->phone, $employee->job_title_id])
        ->toBe(['RTNAME مرشح', $this->w->it->id, '07801230000', $this->title->id]);
    expect(rcNote($this->w->hr, $this->cand, 'general', 'after')->status())->toBe(422)
        ->and(rcCall($this->w->hr, 'GET', "/api/v1/candidates/{$this->cand}")->json('data.abilities.convert'))->toBeFalse();
});

it('R9: moving a candidate to another department tells that head; pushes of recruitment kinds are generic', function () {
    $opsHead = CoreWorld::user($this->w->ops);
    $this->w->ops->update(['manager_employee_id' => $opsHead->employee_id]);
    rcCall($this->w->hr, 'PATCH', "/api/v1/candidates/{$this->cand}", ['department_id' => $this->w->ops->id])->assertOk();
    expect(DB::table('notifications')->where('notifiable_id', $opsHead->id)->where('type', 'recruitment_candidate_new')->count())->toBe(1)
        ->and(rcCall($this->w->itManager, 'GET', "/api/v1/candidates/{$this->cand}")->status())->toBe(404);
    expect(QueueWebPush::isSensitive('recruitment_candidate_new'))->toBeTrue()
        ->and(QueueWebPush::isSensitive('recruitment_notes_added'))->toBeTrue();
});

it('R7: the purge writes no personal value to the audit log and leaves an accepted or converted candidate alone', function () {
    $kept = rcCandidate($this->w->hr, $this->w->it->id, ['full_name' => 'RTKEEP']);
    rcStage($this->w->hr, $this->cand, 'rejected', ['rejection_reason' => 'experience'])->assertOk();
    $this->travelTo('2027-06-01 10:00:00');
    Artisan::call('recruitment:purge');
    expect(DB::table('candidates')->where('id', $kept)->value('full_name'))->toBe('RTKEEP')
        ->and(DB::table('candidates')->where('id', $this->cand)->value('purged_at'))->not->toBeNull();
    $purge = DB::table('audit_logs')->where('subject_id', $this->cand)->where('action', 'candidate.purged')->first();
    expect($purge)->not->toBeNull()->and($purge->old_values)->toBeNull()->and($purge->new_values)->toBeNull();
    expect(rcCall($this->w->hr, 'PATCH', "/api/v1/candidates/{$this->cand}", ['full_name' => 'back'])->status())->toBe(422);
});

it('the CV file route checks the signature before looking the candidate up: unknown and real ids answer alike unsigned', function () {
    app('auth')->forgetGuards();
    $unknown = $this->get('/api/v1/candidates/'.str()->uuid7().'/cv-file');
    $real = $this->get("/api/v1/candidates/{$this->cand}/cv-file");
    expect($unknown->status())->toBe(403)->and($real->status())->toBe(403)
        ->and((string) $unknown->getContent())->not->toContain('Candidate');
});

it('names a note\'s author in the request language', function () {
    $this->w->hr->employee->update(['full_name_ar' => 'منى الحسيني', 'full_name_en' => 'Muna Al-Husseini']);
    rcAs($this->w->hr);
    $this->withHeader('Accept-Language', 'en')->postJson("/api/v1/candidates/{$this->cand}/notes", ['kind' => 'general', 'body' => 'Strong portfolio.'])
        ->assertSuccessful()->assertJsonPath('data.author.name', 'Muna Al-Husseini');
    $this->withHeader('Accept-Language', 'ar')->getJson("/api/v1/candidates/{$this->cand}/notes")->assertOk()->assertJsonPath('data.0.author.name', 'منى الحسيني');
});
