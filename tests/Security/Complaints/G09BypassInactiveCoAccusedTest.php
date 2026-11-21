<?php

declare(strict_types=1);

/*
 * BYPASS PROBE G-09 / H-06 (slave1 re-verify). Asserts the SAFE behaviour; FAILS while the bypass works.
 * Fix: PreviewComplaintLevel::liveLevel() re-runs resolve() on forward / escalation
 * (src/Modules/Complaints/Actions/PreviewComplaintLevel.php:~92-108). resolve() throws a ValidationException as soon as ANY
 * accused employee is no longer `status = active` (:59 "accused_unknown"), and liveLevel() catches it and falls back to the
 * FROZEN minimum (:104), silently dropping the live check for the OTHER accused.
 * Scenario: normal complaint against a colleague AND an OPS worker. The OPS worker is terminated; the colleague then joins
 * HR. The IT manager forwards (or the complaint escalates) → it lands in HR at level normal → the other HR members read a
 * complaint against their HR colleague (the exact G-09 harm). Safe: very confidential, CEO channel, HR sees nothing.
 */

use Illuminate\Support\Facades\DB;
use Modules\Complaints\Actions\ForwardComplaint;
use Modules\Complaints\Actions\ProcessOverdueComplaints;
use Modules\Complaints\Contracts\ComplaintVisibility;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Enums\ViewerRole;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();
    $this->vis = app(ComplaintVisibility::class);
});

it('G-09 bypass: a terminated co-accused does not disable the live level re-check on forward', function () {
    $c = CoreWorld::file($this->w->employee, [$this->w->colleague, $this->w->opsWorker]);
    expect($c->level)->toBe(ComplaintLevel::Normal);

    $this->w->opsWorker->employee?->update(['status' => 'terminated']);
    $this->w->colleague->assignRole('hr');

    app(ForwardComplaint::class)->handle($c, $this->w->itManager->fresh());

    expect($c->refresh()->level)->toBe(ComplaintLevel::VeryConfidential)
        ->and($this->vis->viewerRole($this->w->hr->fresh(), $c))->toBe(ViewerRole::None);
});

it('G-09 bypass: a terminated co-accused does not disable the live level re-check on escalation', function () {
    $c = CoreWorld::file($this->w->employee, [$this->w->colleague, $this->w->opsWorker]);
    $this->w->opsWorker->employee?->update(['status' => 'terminated']);
    $this->w->colleague->assignRole('hr');

    $this->travelTo('2027-01-15 10:00:00'); // well past due
    app(ProcessOverdueComplaints::class)->handle();

    expect($c->refresh()->escalated_at)->not->toBeNull()
        ->and($c->level)->toBe(ComplaintLevel::VeryConfidential)
        ->and($this->vis->viewerRole($this->w->hr->fresh(), $c))->toBe(ViewerRole::None);
});
