<?php

declare(strict_types=1);

/*
 * BYPASS PROBE (re-verification, belongs in tests/Security/Workflow/). G-10 / H-04: manual punches for oneself are now
 * refused (StoreManualPunchRequest.php:26-31), but HR can still give itself punches through the FILE IMPORT:
 * POST /attendance/imports with an attlog line under its OWN fingerprint PIN. ImportAttendanceFileRequest.php:21-24 only
 * checks attendance.manage, ImportAttendanceFile → PunchRecorder::recordWithoutDispatch applies source=import rows
 * immediately (the quarantine at PunchRecorder.php:102 is for source=device only), back-dated up to the parser limits.
 * Safe: the HR member's own row is refused / skipped / quarantined: no VALID punch of the importer exists afterwards.
 */

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Identity\Enums\Role;

require_once dirname(__DIR__, 2).'/Feature/Leave/Support/helpers.php';
require_once dirname(__DIR__, 2).'/Feature/Employees/Support/helpers.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
});

it('G-10 bypass: HR cannot import a punch for its own fingerprint PIN', function () {
    lvSetup();
    $this->travelTo('2026-11-25 12:00:00');
    $self = lvEmployee(['fingerprint_id' => '900']);
    Sanctum::actingAs(userWithRoles([Role::Hr], employee: $self));

    $file = UploadedFile::fake()->createWithContent('attlog.dat', "      900\t2026-11-10 07:55:00\t1\t0\t1\t0\r\n");
    $this->post('/api/v1/attendance/imports', ['file' => $file], ['Accept' => 'application/json']);

    expect(AttendancePunch::query()->where('employee_id', $self->id)->valid()->count())
        ->toBe(0, 'G-10: HR erased its own absence on 10 Nov through a file import');
});
