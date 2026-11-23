<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (the decisions REC-R5, REC-R6, REC-R7, REC-R8 + §6 tests, FULL tier, security review, 2026-11-23). Target: tests/Security/Recruitment/.
 * Written from the plan only (not from the implementation). Picks: RecruitmentSupport.php.
 * - REC-R5: no national id or birth date is ever stored for a candidate;
 * - REC-R6: only HR converts, only an ACCEPTED candidate, only ONCE (a second / racing convert creates no second employee);
 * the candidate links to the employee and becomes read-only; nothing onboarding-related starts;
 * - REC-R8: rejecting needs a reason from the list (+ "other"); a missing or unknown reason → 422;
 * - REC-R7: 6 months after rejection the purge (recruitment:purge) deletes the CV file, the notes, the name and the contacts,
 * and keeps only the anonymous record (department, job title, source, stage dates, the reason category); the free
 * text is deleted with the notes; earlier, nothing is purged.
 * Tagged: fails today (no recruitment).
 */

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Modules\Organization\Models\JobTitle;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

require_once __DIR__.'/RecruitmentSupport.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    Storage::fake('local');
    $this->travelTo('2026-11-23 10:00:00');
    $this->w = rcWorld();
    $this->title = JobTitle::factory()->create();
    $this->cand = rcCandidate($this->w->hr, $this->w->it->id, ['full_name' => 'RCNAME سامر حسين', 'phone' => '07805554433', 'email' => 'rcpurge@example.test', 'job_title_id' => $this->title->id]);
});

/** DECIDED: the POST employees fields CreateEmployee needs; name, phone, email, department and job title are pre-filled from the candidate. */
function rlConvertBody(stdClass|CoreWorld $w, string $n): array
{
    return ['employee_number' => "RC-{$n}", 'hire_date' => '2026-12-01', 'employment_type' => 'permanent', 'gender' => 'male'];
}

it('RECRUIT (REC-R5): the candidate table holds no national id or birth date', function () {
    expect(Schema::hasTable('candidates'))->toBeTrue('setup: no candidates table');
    foreach (['national_id', 'national_id_number', 'birth_date', 'date_of_birth'] as $column) {
        expect(Schema::hasColumn('candidates', $column))->toBeFalse("R5: candidates.{$column} exists");
    }
});

it('RECRUIT (REC-R6): only HR converts, only an accepted candidate, only once; then the candidate is read-only', function () {
    expect(rcCall($this->w->hr, 'POST', "/api/v1/candidates/{$this->cand}/convert", rlConvertBody($this->w, '1'))->status())->toBe(422, 'R6: a candidate in `new` was converted');
    rcStage($this->w->hr, $this->cand, 'interview', ['interview_at' => '2026-11-25 10:00'])->assertOk();
    rcStage($this->w->hr, $this->cand, 'accepted')->assertOk();
    foreach (['itManager', 'ceo', 'deputy', 'employee'] as $who) {
        expect(rcCall($this->w->{$who}, 'POST', "/api/v1/candidates/{$this->cand}/convert", rlConvertBody($this->w, '1'))->status())->toBeIn([403, 404], "R6: {$who} converted");
    }
    $employees = DB::table('employees')->count();
    $converted = rcCall($this->w->hr, 'POST', "/api/v1/candidates/{$this->cand}/convert", rlConvertBody($this->w, '1'));
    expect($converted->status())->toBe(201, 'R6: HR cannot convert an accepted candidate: '.mb_substr((string) $converted->getContent(), 0, 200))
        ->and($converted->json('data.employee_id'))->toBe(DB::table('candidates')->where('id', $this->cand)->value('converted_employee_id'));
    expect(rcCall($this->w->admin, 'POST', "/api/v1/candidates/{$this->cand}/convert", rlConvertBody($this->w, '2'))->status())->toBeIn([409, 422], 'R6: a second convert');
    expect(DB::table('employees')->count())->toBe($employees + 1, 'R6: the candidate was converted twice')
        ->and(DB::table('candidates')->where('id', $this->cand)->value('converted_employee_id'))->not->toBeNull();
    rcCall($this->w->hr, 'PATCH', "/api/v1/candidates/{$this->cand}", ['full_name' => 'changed after conversion']);
    expect(rcStage($this->w->hr, $this->cand, 'rejected', ['rejection_reason' => 'other'])->status())->toBeIn([409, 422], 'R6: a converted candidate changed stage')
        ->and(DB::table('candidates')->where('id', $this->cand)->value('full_name'))->toBe('RCNAME سامر حسين', 'R6: a converted candidate was edited');
    foreach (['onboardings', 'onboarding_tasks'] as $table) {
        expect(Schema::hasTable($table) && DB::table($table)->exists())->toBeFalse('R6: something onboarding-related started');
    }
});

it('RECRUIT (REC-R8): rejecting needs a reason from the list; a missing or unknown one → 422', function () {
    foreach ([[], ['rejection_reason' => 'looks'], ['rejection_reason' => '']] as $body) {
        expect(rcStage($this->w->hr, $this->cand, 'rejected', $body)->status())->toBe(422, 'R8: a rejection with '.json_encode($body).' was accepted');
    }
    expect(DB::table('candidates')->where('id', $this->cand)->value('stage'))->toBe('new');
    expect(rcStage($this->w->hr, $this->cand, 'rejected', ['rejection_reason' => 'other', 'rejection_note' => 'RCREJECTNOTE'])->status())->toBe(200);
});

it('RECRUIT (REC-R7): 6 months after rejection the purge keeps only the anonymous record; earlier nothing is purged', function () {
    rcAs($this->w->hr);
    test()->withHeaders(['Accept' => 'application/json'])->post("/api/v1/candidates/{$this->cand}/cv", ['cv' => UploadedFile::fake()->createWithContent('cv.pdf', "%PDF-1.4\n%%EOF\n")])->assertSuccessful();
    rcNote($this->w->hr, $this->cand, 'general', 'RCPURGENOTE')->assertCreated();
    rcStage($this->w->hr, $this->cand, 'rejected', ['rejection_reason' => 'experience', 'rejection_note' => 'RCPURGEREASON'])->assertOk();

    $this->travelTo('2027-05-20 10:00:00'); // < 6 months
    Artisan::call('recruitment:purge');
    expect(DB::table('candidates')->where('id', $this->cand)->value('full_name'))->toBe('RCNAME سامر حسين', 'R7: purged before 6 months');

    $this->travelTo('2027-05-24 10:00:00'); // > 6 months
    Artisan::call('recruitment:purge');
    $row = (array) DB::table('candidates')->where('id', $this->cand)->first();
    expect($row)->not->toBe([], 'R7: the anonymous record was deleted too')
        ->and([$row['department_id'], $row['job_title_id'], $row['source'], $row['rejected_reason'] ?? $row['rejection_reason'] ?? null])
        ->toBe([$this->w->it->id, $this->title->id, 'advert', 'experience'], 'R7: the anonymous record lost department / job title / source / reason');
    $blob = (string) json_encode($row, JSON_UNESCAPED_UNICODE);
    foreach (['RCNAME', '07805554433', 'rcpurge@example.test', 'RCPURGEREASON'] as $needle) {
        expect(str_contains($blob, $needle))->toBeFalse("R7: the purged record keeps {$needle}");
    }
    $audit = (string) json_encode(DB::table('audit_logs')->get()->all(), JSON_UNESCAPED_UNICODE);
    foreach (['RCNAME', '07805554433', 'rcpurge@example.test', 'RCPURGENOTE', 'RCPURGEREASON'] as $needle) {
        expect(str_contains($audit, $needle))->toBeFalse("R7 (owner): an audit row still holds {$needle} after the purge");
    }
    expect(DB::table('candidate_notes')->where('candidate_id', $this->cand)->exists())->toBeFalse('R7: notes survive the purge')
        ->and(Storage::disk('local')->allFiles())->toBe([], 'R7: the CV file survives the purge');
});
