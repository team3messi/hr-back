<?php

declare(strict_types=1);

/*
 * BYPASS PROBE G-09 / H-06 via the NEW G-40 path (slave1 re-verify). Asserts the SAFE behaviour; FAILS while it works.
 * RerouteComplaintsOnManagerChange moves an open department-manager complaint to HR when the manager changes, but routes it
 * with the FROZEN level (src/Modules/Complaints/Actions/RerouteComplaintsOnManagerChange.php:61
 * `channelFor($complaint, $complaint->level, ComplaintChannel::Hr)`), no PreviewComplaintLevel::liveLevel() — unlike
 * ForwardComplaint / ProcessOverdueComplaints. It is a forward to HR in all but name.
 * Scenario: normal complaint against a colleague; the colleague joins HR; IT gets a new manager → the complaint is
 * rerouted to HR at level normal → the other HR members read a complaint against their HR colleague.
 * Safe: the reroute re-checks the level (raise only) → very confidential → CEO channel; HR sees nothing.
 */

use Illuminate\Support\Facades\DB;
use Modules\Complaints\Contracts\ComplaintVisibility;
use Modules\Complaints\Enums\ComplaintChannel;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Enums\ViewerRole;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();
    $this->vis = app(ComplaintVisibility::class);
});

it('G-09 bypass: a reroute on manager change re-evaluates the forced level like a forward', function () {
    $c = CoreWorld::file($this->w->employee, [$this->w->colleague]);
    expect($c->channel)->toBe(ComplaintChannel::DepartmentManager);

    $this->w->colleague->assignRole('hr');
    $newManager = CoreWorld::user($this->w->it);
    $this->w->it->update(['manager_employee_id' => $newManager->employee_id]);

    $c->refresh();
    expect($c->channel)->not->toBe(ComplaintChannel::DepartmentManager) // rerouted (precondition)
        ->and($c->level)->toBe(ComplaintLevel::VeryConfidential)
        ->and($this->vis->viewerRole($this->w->hr->fresh(), $c))->toBe(ViewerRole::None)
        ->and($this->vis->viewerRole($this->w->admin->fresh(), $c))->toBe(ViewerRole::None);
});
