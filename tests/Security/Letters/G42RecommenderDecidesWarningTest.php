<?php

declare(strict_types=1);

/*
 * Security spec: G-42 (Low-Med, owner promotion): a Deputy CEO who manages a department recommends a
 * warning against a subordinate, HR records → the employee responds → HR proposes, and then the SAME Deputy decides it:
 * one person both accuses and judges (the two-person rule of V3 is lost). Today POST /warnings/{id}/decide → 200.
 * Safe: the decider is never the recommender → 403 for the Deputy; the case goes to the CEO (cross-check, V18) or
 * waits for them. Tagged: FAILS on d2b4500.
 */

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Letters\Models\Warning;
use Modules\Organization\Models\Department;

require_once dirname(__DIR__, 2).'/Feature/Letters/LetterHelpers.php';

it('G-42: a Deputy CEO cannot decide a warning they recommended themselves', function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    Storage::fake('local');
    $this->travelTo('2026-11-22 10:00:00');
    $u = ltrOrg();

    // The Deputy (A) manages the office department; X works there.
    $office = Department::query()->findOrFail($u['A']->employee->department_id);
    $office->update(['manager_employee_id' => $u['A']->employee_id]);
    $x = ltrUser($office);

    ltrAs($u['A']);
    $id = $this->post('/api/v1/warnings', [
        'employee_id' => $x->employee_id,
        'incident_date' => '2026-11-20',
        'description' => 'Repeated lateness',
        'attachments' => [UploadedFile::fake()->createWithContent('evidence.pdf', "%PDF-1.4\nx\n%%EOF")],
    ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');

    ltrAs($u['H']);
    $this->postJson("/api/v1/warnings/{$id}/record")->assertOk();
    ltrAs($x);
    $this->postJson("/api/v1/warnings/{$id}/respond", ['response' => 'I had an emergency'])->assertOk();
    ltrAs($u['H']);
    $this->postJson("/api/v1/warnings/{$id}/propose", ['level' => 'note', 'proposal_text' => 'First note'])->assertOk();
    // V47: HR issues alone now; the rule still guards a case left waiting in `proposed` from before.
    Warning::query()->whereKey($id)->update(['status' => 'proposed', 'number' => null, 'decision' => null, 'decided_at' => null]);

    ltrAs($u['A']);
    $this->postJson("/api/v1/warnings/{$id}/decide", ['decision' => 'approved'])->assertForbidden();
});
