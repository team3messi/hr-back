<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (the decisions TR-T1–TR-T8, LIGHT tier: the module's own rules, security review, 2026-11-23). Target: tests/Security/Training/.
 * Written from the plan only (not from the implementation).
 * PICKED CONTRACT (CONFIRMED 2026-11-23; permission `training.manage`, HR):
 * - POST trainings (multipart) {course_name, provider, starts_on, ends_on, hours, certificate?, employee_id? (HR only)}
 * → 201 {data.id}: an employee submits ITS OWN (an employee_id from a non-HR is refused or ignored); HR may add one
 * for any employee;
 * - GET trainings (scoped list), GET trainings/{id}; POST trainings/{id}/approve; POST …/reject {reason};
 * POST …/withdraw; GET trainings/{id}/certificate-link → {url} (5-min signed);
 * - on approval the certificate becomes an employee document of the new type `training_certificate`.
 * TR-T1/TR-T4: HR decides (approve / reject with a reason); an HR member's own submission by another HR member, or the CEO /
 * Deputy only when none (H-04). TR-T3: a rejected record is not editable; only the owner withdraws, only under review.
 * TR-T5: employee own; head its department (view only); HR all; CEO / Deputy all, read-only; others 404. TR-T2 certificate
 * PDF / JPG / PNG by content, ≤ 10 MB. TR-T7 hours 0.5–500, end ≥ start. TR-T8 HR told of a submission, the employee of the
 * decision (with the reason); the head nothing.
 * Tagged: fails today (no trainings).
 */

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

function tgAs(User $u): void
{
    app('auth')->forgetGuards();
    Sanctum::actingAs($u->fresh());
}

function tgCall(User $u, string $method, string $uri, array $body = []): TestResponse
{
    tgAs($u);
    DB::beginTransaction();
    try {
        $r = test()->withHeaders(['Accept' => 'application/json'])->{strtolower($method) === 'get' ? 'get' : strtolower($method)}($uri, $body);
        DB::commit();
    } catch (Throwable $e) {
        DB::rollBack();

        throw $e;
    }

    return $r;
}

function tgPdf(): UploadedFile
{
    return UploadedFile::fake()->createWithContent('cert.pdf', "%PDF-1.4\n%%EOF\n");
}

function tgSubmit(User $u, array $extra = []): TestResponse
{
    return tgCall($u, 'POST', '/api/v1/trainings', ['course_name' => 'TRCOURSE إدارة المشاريع', 'provider' => 'معهد التدريب', 'starts_on' => '2026-10-01',
        'ends_on' => '2026-10-05', 'hours' => '20', 'certificate' => tgPdf(), ...$extra]);
}

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    Storage::fake('local');
    $this->travelTo('2026-11-23 10:00:00');
    $this->w = CoreWorld::build();
});

it('TRAINING (TR-T1, TR-T4): an employee submits only its own; HR decides; nobody approves its own; an HR member\'s own goes to another HR member', function () {
    $own = tgSubmit($this->w->employee, ['employee_id' => $this->w->colleague->employee_id]);
    expect($own->status())->toBeIn([201, 403, 422]);
    if ($own->status() === 201) {
        expect(DB::table('trainings')->where('id', $own->json('data.id'))->value('employee_id'))->toBe($this->w->employee->employee_id, 'T1: an employee submitted for someone else');
    }
    $id = (string) tgSubmit($this->w->employee)->assertCreated()->json('data.id');
    foreach (['employee', 'itManager', 'ceo', 'deputy', 'sysadmin'] as $who) {
        expect(tgCall($this->w->{$who}, 'POST', "/api/v1/trainings/{$id}/approve")->status())->toBeIn([403, 404], "T4: {$who} approved");
    }
    expect(tgCall($this->w->hr, 'POST', "/api/v1/trainings/{$id}/approve")->status())->toBe(200);

    $hrOwn = (string) tgSubmit($this->w->hr)->assertCreated()->json('data.id');
    expect(tgCall($this->w->hr, 'POST', "/api/v1/trainings/{$hrOwn}/approve")->status())->toBe(403, 'T4: an HR member approved its own training')
        ->and(tgCall($this->w->ceo, 'POST', "/api/v1/trainings/{$hrOwn}/approve")->status())->toBe(403, 'T4: the CEO decided while another HR member exists')
        ->and(tgCall($this->w->admin, 'POST', "/api/v1/trainings/{$hrOwn}/approve")->status())->toBe(200);
    $this->w->admin->forceFill(['is_active' => false])->save();
    $hrOwn2 = (string) tgSubmit($this->w->hr, ['course_name' => 'second'])->assertCreated()->json('data.id');
    expect(tgCall($this->w->deputy, 'POST', "/api/v1/trainings/{$hrOwn2}/approve")->status())->toBe(200, 'T4: the Deputy cannot decide although no other HR member exists');
});

it('TRAINING (TR-T3, TR-T8): rejection needs a reason and notifies the employee; a rejected record is not editable; only the owner withdraws, only under review', function () {
    $id = (string) tgSubmit($this->w->employee)->assertCreated()->json('data.id');
    expect(DB::table('notifications')->where('notifiable_id', $this->w->hr->id)->where('data', 'like', '%training%')->exists())->toBeTrue('T8: HR is not told of the submission')
        ->and(DB::table('notifications')->where('notifiable_id', $this->w->itManager->id)->where('data', 'like', '%training%')->exists())->toBeFalse('T8: the head is notified');
    expect(tgCall($this->w->colleague, 'POST', "/api/v1/trainings/{$id}/withdraw")->status())->toBe(404, 'T3: someone else withdrew it');
    expect(tgCall($this->w->hr, 'POST', "/api/v1/trainings/{$id}/reject", [])->status())->toBe(422, 'T1: a rejection without a reason');
    tgCall($this->w->hr, 'POST', "/api/v1/trainings/{$id}/reject", ['reason' => 'TRREASON certificate unreadable'])->assertOk();
    expect(str_contains((string) json_encode(DB::table('notifications')->where('notifiable_id', $this->w->employee->id)->get()->all(), JSON_UNESCAPED_UNICODE), 'TRREASON'))->toBeTrue('T8: the employee is not told the reason');
    expect(tgCall($this->w->employee, 'PATCH', "/api/v1/trainings/{$id}", ['hours' => '30'])->status())->toBeIn([403, 404, 405, 409, 422], 'T3: a rejected record was edited')
        ->and(tgCall($this->w->employee, 'POST', "/api/v1/trainings/{$id}/withdraw")->status())->toBeIn([409, 422], 'T3: a rejected record was withdrawn')
        ->and((string) DB::table('trainings')->where('id', $id)->value('hours'))->toStartWith('20');
});

it('TRAINING (TR-T5): employee own, head its department (read-only), HR all, CEO / Deputy all read-only; others 404', function () {
    $id = (string) tgSubmit($this->w->employee)->assertCreated()->json('data.id');
    $fail = [];
    foreach (['employee' => 200, 'itManager' => 200, 'hr' => 200, 'ceo' => 200, 'deputy' => 200, 'colleague' => 404, 'opsWorker' => 404, 'gmManager' => 404, 'sysadmin' => 404] as $who => $want) {
        $s = tgCall($this->w->{$who}, 'GET', "/api/v1/trainings/{$id}")->status();
        if ($s !== $want) {
            $fail[] = "{$who}: {$s} (expected {$want})";
        }
        $listed = in_array($id, collect((array) tgCall($this->w->{$who}, 'GET', '/api/v1/trainings?per_page=100')->json('data'))->pluck('id')->all(), true);
        if ($listed !== ($want === 200)) {
            $fail[] = "{$who}: list ".($listed ? 'shows' : 'misses').' it';
        }
    }
    foreach (['itManager', 'ceo', 'deputy'] as $who) {
        if (tgCall($this->w->{$who}, 'POST', "/api/v1/trainings/{$id}/reject", ['reason' => 'x'])->status() === 200) {
            $fail[] = "{$who} decided (read-only)";
        }
    }
    expect(tgSubmit($this->w->itManager, ['employee_id' => $this->w->employee->employee_id])->status() === 201
        && DB::table('trainings')->where('employee_id', $this->w->employee->employee_id)->count() > 1)->toBeFalse('T5: the head submitted for its employee');
    expect($fail)->toBe([], "T5:\n".implode("\n", $fail));
});

it('TRAINING (TR-T2, TR-T7): certificate PDF / JPG / PNG by content ≤ 10 MB; hours 0.5–500; end ≥ start; approval archives it as training_certificate', function () {
    foreach (['a disguised file' => ['certificate' => UploadedFile::fake()->createWithContent('c.pdf', '<?php 1;')], 'an 11 MB PDF' => ['certificate' => UploadedFile::fake()->create('c.pdf', 11 * 1024, 'application/pdf')],
        'hours 0.4' => ['hours' => '0.4'], 'hours 501' => ['hours' => '501'], 'end before start' => ['ends_on' => '2026-09-01']] as $what => $extra) {
        expect(tgSubmit($this->w->employee, $extra)->status())->toBe(422, "T2/T7: {$what} is accepted");
    }
    $id = (string) tgSubmit($this->w->employee)->assertCreated()->json('data.id');
    tgCall($this->w->hr, 'POST', "/api/v1/trainings/{$id}/approve")->assertOk();
    $type = DB::table('document_types')->where('code', 'training_certificate')->value('id');
    expect($type)->not->toBeNull('T2: no training_certificate document type')
        ->and(DB::table('employee_documents')->where('employee_id', $this->w->employee->employee_id)->where('document_type_id', $type)->exists())->toBeTrue('T2: the approved certificate is not archived');
    expect(tgCall($this->w->colleague, 'GET', "/api/v1/trainings/{$id}/certificate-link")->status())->toBe(404, 'T2: an outsider got the certificate link');
});
