<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (Phase 10, PHASE_10_PLAN §6 item 6 "Notifications").
 * Scenario: the "export ready / failed" notification is emailed (a download link in a mailbox), sent to someone else
 * (a manager, HR), or carries exported data or the signed link.
 * SAFE: requester only; in-app (database channel, which the existing QueueWebPush listener turns into the push) and
 * never mail (no EmailNotification, no `mail` channel) even though the requester has an email address; the payload
 * (title, body, data, url_path) holds no row value and no link to the file (the app opens the exports page).
 * ASSUMPTION: kind names are not fixed by the plan: the test asserts by notifiable, class and channel, and treats
 * every notification sent while the export runs as an export notification. "Export failed" is covered in
 * ExportLimitsTest (row cap → failed).
 * FAILS today: POST /api/v1/exports does not exist (404) → no notification.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Modules\Employees\Models\Employee;

require_once __DIR__.'/ExportsSupport.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->x = expWorld();
});

it('EXP: (8) "export ready" goes to the requester only, in-app, never by email, without data or link', function (string $viewer, string $list) {
    $name = 'ZZNOTIFMARK Person';
    Employee::factory()->inDepartment($this->x->w->it)->create(['full_name_ar' => $name, 'full_name_en' => $name]);
    $u = expViewer($this->x, $viewer);
    expect($u->email)->not->toBeEmpty('setup: the requester needs an email address to prove no mail is sent');

    Notification::fake();
    expRun($u, $list, []);
    $others = array_values(array_diff([$name, $this->x->w->employee->employee->full_name_ar, $this->x->w->colleague->employee->full_name_ar], [$u->employee?->full_name_ar]));
    expAssertRequesterOnlyNoMail($u, $others);
})->with([
    'hr employees' => ['hr', 'employees'],
    'dept head leave_requests' => ['dept_head', 'leave_requests'],
    'employee leave_requests' => ['employee', 'leave_requests'],
]);
