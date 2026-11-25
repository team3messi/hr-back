<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Modules\Attendance\Enums\PunchSource;
use Modules\Attendance\Events\PunchesRecorded;
use Modules\Attendance\Models\AttendanceImportBatch;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;

require_once __DIR__.'/../Calendar/helpers.php';

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->travelTo('2026-11-25 12:00:00');
});

function attendanceLogUpload(string $contents, string $name = 'attlog.dat'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, $contents);
}

/** Roles without attendance.manage. @return array<string, array{Role}> */
function nonManagerRoles(): array
{
    return [...plainRoles(), 'deputy_ceo' => [Role::DeputyCeo]];
}

describe('POST attendance/imports', function () {
    it('imports a ZKTeco attlog file: matches, duplicates, unmatched and invalid lines', function () {
        Event::fake([PunchesRecorded::class]);
        $employee = Employee::factory()->create(['fingerprint_id' => '1']);
        $hr = actingAsUser(userWithRoleList(Role::Hr));

        $attlog = implode("\r\n", [
            "        1\t2026-11-22 08:03:00\t1\t0\t1\t0",
            "        1\t2026-11-22 16:05:10\t1\t1\t1\t0",
            "        1\t2026-11-22 08:03:00\t1\t0\t1\t0",   // duplicate in the file
            '',                                             // blank: not a row
            "       77\t2026-11-22 08:30:00\t1\t0\t1\t0",   // unknown fingerprint
            "        1\t2026-02-30 08:00:00\t1\t0\t1\t0",   // impossible date
            'garbage',                                      // no tab
            "\t2026-11-22 09:00:00",                        // empty fingerprint
        ])."\r\n";

        $response = $this->post('/api/v1/attendance/imports', ['file' => attendanceLogUpload($attlog)], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.format', 'attlog')
            ->assertJsonPath('data.file_name', 'attlog.dat')
            ->assertJsonPath('data.rows_total', 7)
            ->assertJsonPath('data.rows_imported', 2)
            ->assertJsonPath('data.rows_duplicate', 1)
            ->assertJsonPath('data.rows_unmatched', 1)
            ->assertJsonPath('data.rows_invalid', 3)
            ->assertJsonPath('data.imported_by_user_id', $hr->id)
            ->assertJsonPath('data.invalid_lines', [
                ['line' => 6, 'reason' => 'punched_at', 'message' => __('attendance_import.invalid.punched_at')],
                ['line' => 7, 'reason' => 'columns', 'message' => __('attendance_import.invalid.columns')],
                ['line' => 8, 'reason' => 'fingerprint_id', 'message' => __('attendance_import.invalid.fingerprint_id')],
            ]);

        $batch = AttendanceImportBatch::query()->findOrFail($response->json('data.id'));
        $punches = AttendancePunch::query()->where('import_batch_id', $batch->id)->orderBy('punched_at')->get();

        expect($punches)->toHaveCount(3)
            ->and($punches->every(fn (AttendancePunch $p) => $p->source === PunchSource::Import))->toBeTrue()
            ->and($punches[0]->employee_id)->toBe($employee->id)
            ->and($punches[0]->punched_at->toIso8601String())->toBe('2026-11-22T08:03:00+03:00') // Asia/Baghdad
            ->and($punches[0]->raw)->toBe(['line' => 1, 'text' => "        1\t2026-11-22 08:03:00\t1\t0\t1\t0"])
            ->and($punches[1]->employee_id)->toBeNull()
            ->and($punches[1]->fingerprint_id)->toBe('77');

        Event::assertDispatched(PunchesRecorded::class, fn (PunchesRecorded $e) => $e->employeeId === $employee->id && $e->dates === ['2026-11-22']);
    });

    it('imports a CSV (auto-detected, BOM, any column order, extra columns ignored)', function () {
        $employee = Employee::factory()->create(['fingerprint_id' => '1001']);
        actingAsUser(userWithRoleList(Role::Hr));

        $csv = "\u{FEFF}Punched_At,note,fingerprint_id\n2026-11-22 07:58:00,x,1001\n\"2026-11-22 15:00:00\",,\"1001\"\n2026-11-22 15:00,y,1001\n2026-11-22 16:00:00\n";

        $this->post('/api/v1/attendance/imports', ['file' => attendanceLogUpload($csv, 'export.csv')], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.format', 'csv')
            ->assertJsonPath('data.rows_total', 4)
            ->assertJsonPath('data.rows_imported', 2)
            ->assertJsonPath('data.rows_duplicate', 1) // 15:00 (Y-m-d H:i, seconds = 0) = the 15:00:00 line
            ->assertJsonPath('data.rows_invalid', 1)
            ->assertJsonPath('data.invalid_lines', [['line' => 5, 'reason' => 'columns', 'message' => __('attendance_import.invalid.columns')]]);

        expect(AttendancePunch::query()->where('employee_id', $employee->id)->count())->toBe(2);
    });

    it('re-importing the same file stores nothing new', function () {
        Employee::factory()->create(['fingerprint_id' => '5']);
        actingAsUser(userWithRoleList(Role::Hr));
        $attlog = "5\t2026-11-22 08:00:00\t1\t0\n5\t2026-11-22 16:00:00\t1\t0\n";

        $this->post('/api/v1/attendance/imports', ['file' => attendanceLogUpload($attlog)], ['Accept' => 'application/json'])->assertJsonPath('data.rows_imported', 2);
        $this->post('/api/v1/attendance/imports', ['file' => attendanceLogUpload($attlog)], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.rows_imported', 0)
            ->assertJsonPath('data.rows_duplicate', 2);

        expect(AttendancePunch::query()->count())->toBe(2)
            ->and(AttendanceImportBatch::query()->count())->toBe(2);
    });

    it('reports only the first 20 invalid lines but counts all of them', function () {
        actingAsUser(userWithRoleList(Role::Hr));
        $attlog = implode("\n", array_fill(0, 25, "1\tnot-a-time"));

        $this->post('/api/v1/attendance/imports', ['file' => attendanceLogUpload($attlog), 'format' => 'attlog'], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.rows_total', 25)
            ->assertJsonPath('data.rows_invalid', 25)
            ->assertJsonCount(20, 'data.invalid_lines')
            ->assertJsonPath('data.invalid_lines.19.line', 20);
    });

    it('accepts Y-m-d H:i, rejects other time formats, future punches and punches older than 2 years', function () {
        $employee = Employee::factory()->create(['fingerprint_id' => '7']);
        actingAsUser(userWithRoleList(Role::Hr)); // now = 2026-11-25 12:00:00 Asia/Baghdad

        $attlog = implode("\n", [
            "0007\t2026-11-25 08:00",        // seconds = 0; leading zeros match employee '7'
            "7\t2026-11-25 12:05:00",        // exactly now + 5 min: allowed
            "7\t2026-11-25 12:05:01",        // future
            "7\t2024-11-25 11:59:59",        // 1 second older than 2 years: too old
            "7\t2024-11-25 12:00:00",        // exactly 2 years: allowed
            "7\t25/11/2026 08:00:00",        // ambiguous format
            "7\t2026-11-25T08:00:00",
            "7\t2026-11-25 8:00:00",
        ]);

        $response = $this->post('/api/v1/attendance/imports', ['file' => attendanceLogUpload($attlog)], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.rows_imported', 3)
            ->assertJsonPath('data.rows_invalid', 5)
            ->assertJsonPath('data.invalid_lines.0', ['line' => 3, 'reason' => 'future', 'message' => __('attendance_import.invalid.future')])
            ->assertJsonPath('data.invalid_lines.1', ['line' => 4, 'reason' => 'too_old', 'message' => __('attendance_import.invalid.too_old')])
            ->assertJsonPath('data.invalid_lines.2.reason', 'punched_at')
            ->assertJsonPath('data.invalid_lines.3.reason', 'punched_at')
            ->assertJsonPath('data.invalid_lines.4.reason', 'punched_at');

        expect(AttendancePunch::query()->where('employee_id', $employee->id)->orderBy('punched_at')->pluck('punched_at')->map->toIso8601String()->all())
            ->toBe(['2024-11-25T12:00:00+03:00', '2026-11-25T08:00:00+03:00', '2026-11-25T12:05:00+03:00']);

        // The invalid lines are kept on the batch.
        $this->getJson('/api/v1/attendance/imports/'.$response->json('data.id'))
            ->assertJsonCount(5, 'data.invalid_lines')
            ->assertJsonPath('data.invalid_lines.0.line', 3);
    });

    it('checks encoding only on the fingerprint ID and time; other columns may be in any encoding', function () {
        $employee = Employee::factory()->create(['fingerprint_id' => '1']);
        actingAsUser(userWithRoleList(Role::Hr));

        $attlog = implode("\n", [
            "1\t2026-11-22 08:00:00",
            "1\x00\t2026-11-22 09:00:00",            // NUL in the fingerprint ID
            "1\t2026-11-22 10:00:00\t\xC7\xE1\x00",   // Windows-1256 + NUL in an ignored column: fine
            "1\t2026-11-22 11:00:00\x1B",            // control character in the time
            "\xC3\x28\t2026-11-22 12:00:00",          // invalid UTF-8 fingerprint ID
        ]);

        $this->post('/api/v1/attendance/imports', ['file' => attendanceLogUpload($attlog)], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.rows_imported', 2)
            ->assertJsonPath('data.rows_invalid', 3)
            ->assertJsonPath('data.invalid_lines.0', ['line' => 2, 'reason' => 'encoding', 'message' => __('attendance_import.invalid.encoding')])
            ->assertJsonPath('data.invalid_lines.1', ['line' => 4, 'reason' => 'encoding', 'message' => __('attendance_import.invalid.encoding')])
            ->assertJsonPath('data.invalid_lines.2.line', 5);

        // The raw line is stored scrubbed (invalid bytes replaced, control characters removed).
        $raw = AttendancePunch::query()->where('employee_id', $employee->id)->where('punched_at', '2026-11-22 10:00:00')->sole()->raw;
        expect($raw)->toBe(['line' => 3, 'text' => "1\t2026-11-22 10:00:00\t??"]);
    });

    it('refuses a UTF-16 file and asks for UTF-8', function (string $bom) {
        actingAsUser(userWithRoleList(Role::Hr));
        $content = $bom.mb_convert_encoding("1\t2026-11-22 08:00:00\n", $bom === "\xFF\xFE" ? 'UTF-16LE' : 'UTF-16BE', 'UTF-8');

        $this->post('/api/v1/attendance/imports', ['file' => attendanceLogUpload($content)], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.file.0', __('attendance_import.utf16'));

        expect(AttendanceImportBatch::query()->count())->toBe(0);
    })->with(['LE' => ["\xFF\xFE"], 'BE' => ["\xFE\xFF"]]);

    it('streams a large file of distinct punches in chunks with flat memory', function () {
        Event::fake([PunchesRecorded::class]);
        $employees = Employee::factory()->count(5)->sequence(fn ($s) => ['fingerprint_id' => (string) ($s->index + 1)])->create();
        actingAsUser(userWithRoleList(Role::Hr));

        // 150,000 distinct punches (500 fingerprint IDs x 300 minutes), about 4.3 MB.
        $path = tempnam(sys_get_temp_dir(), 'w4attlog');
        $handle = fopen($path, 'wb');
        $start = CarbonImmutable::parse('2026-11-01 06:00:00');
        for ($minute = 0; $minute < 300; $minute++) {
            $time = $start->addMinutes($minute)->format('Y-m-d H:i:s');
            $buffer = '';
            for ($id = 1; $id <= 500; $id++) {
                $buffer .= "{$id}\t{$time}\t1\t0\t1\t0\r\n";
            }
            fwrite($handle, $buffer);
        }
        fclose($handle);
        expect(filesize($path))->toBeLessThan(5_120 * 1024);
        $file = new UploadedFile($path, 'big.dat', null, null, true);

        memory_reset_peak_usage();
        $before = memory_get_usage();

        $this->post('/api/v1/attendance/imports', ['file' => $file], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.rows_total', 150_000)
            ->assertJsonPath('data.rows_imported', 1_500)
            ->assertJsonPath('data.rows_unmatched', 148_500)
            ->assertJsonPath('data.rows_duplicate', 0)
            ->assertJsonPath('data.rows_invalid', 0);

        $growth = memory_get_peak_usage() - $before;
        unlink($path);

        expect($growth)->toBeLessThan(64 * 1024 * 1024)
            ->and(AttendancePunch::query()->count())->toBe(150_000)
            ->and(AttendancePunch::query()->where('employee_id', $employees[0]->id)->count())->toBe(300);

        // 150 chunks, but one recalculation per employee.
        Event::assertDispatchedTimes(PunchesRecorded::class, 5);
        foreach ($employees as $employee) {
            Event::assertDispatched(PunchesRecorded::class, fn (PunchesRecorded $e) => $e->employeeId === $employee->id && $e->dates === ['2026-11-01']);
        }
    });

    it('dispatches one recalculation per employee with the dates merged across chunks', function () {
        Event::fake([PunchesRecorded::class]);
        $employee = Employee::factory()->create(['fingerprint_id' => '1']);
        actingAsUser(userWithRoleList(Role::Hr));

        // Employee 1 punches in the 1st, 2nd and 3rd chunk (lines 1, 1500, 2500), on two dates; filler is unmatched.
        $lines = [];
        for ($n = 1; $n <= 2_500; $n++) {
            $lines[] = match ($n) {
                1 => "1\t2026-11-20 08:00:00",
                1_500 => "1\t2026-11-21 08:00:00",
                2_500 => "1\t2026-11-20 16:00:00",
                default => (900_000_000 + $n)."\t2026-11-20 08:00:00", // 9 digits: never a factory fingerprint (5 digits)
            };
        }

        $this->post('/api/v1/attendance/imports', ['file' => attendanceLogUpload(implode("\n", $lines))], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.rows_imported', 3)
            ->assertJsonPath('data.rows_unmatched', 2_497);

        Event::assertDispatchedTimes(PunchesRecorded::class, 1);
        Event::assertDispatched(PunchesRecorded::class, fn (PunchesRecorded $e) => $e->employeeId === $employee->id
            && collect($e->dates)->sort()->values()->all() === ['2026-11-20', '2026-11-21']);
    });

    it('honours an explicit format', function () {
        actingAsUser(userWithRoleList(Role::Hr));

        // Forced to attlog, the CSV header line is just an invalid line.
        $this->post('/api/v1/attendance/imports', ['file' => attendanceLogUpload("fingerprint_id,punched_at\n"), 'format' => 'attlog'], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.format', 'attlog')
            ->assertJsonPath('data.rows_invalid', 1);

        $this->post('/api/v1/attendance/imports', ['file' => attendanceLogUpload("1\t2026-11-22 08:00:00\n"), 'format' => 'csv'], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.file.0', __('attendance_import.csv_header_missing'));
    });

    it('rejects files that cannot be read at all, storing nothing', function (string $contents, string $key) {
        actingAsUser(userWithRoleList(Role::Hr));

        $this->post('/api/v1/attendance/imports', ['file' => attendanceLogUpload($contents)], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.file.0', __('attendance_import.'.$key));

        expect(AttendanceImportBatch::query()->count())->toBe(0);
    })->with([
        'empty' => ["\n  \n", 'empty_file'],
        'unknown format' => ["1;2026-11-22 08:00:00\n", 'unknown_format'],
    ]);

    it('validates the upload', function () {
        actingAsUser(userWithRoleList(Role::Hr));

        $this->postJson('/api/v1/attendance/imports', [])->assertUnprocessable()->assertJsonValidationErrors(['file']);
        $this->post('/api/v1/attendance/imports', ['file' => UploadedFile::fake()->create('big.dat', 5_121)], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors(['file']);
        $this->post('/api/v1/attendance/imports', ['file' => attendanceLogUpload("1\t2026-11-22 08:00:00\n"), 'format' => 'xlsx'], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors(['format']);
    });

    it('accepts a file of exactly 5 MB', function () {
        actingAsUser(userWithRoleList(Role::Hr));
        $line = "1\t2026-11-22 08:00:00\t1\t0\t1\t0\n";
        $contents = str_repeat($line, intdiv(5_120 * 1024, strlen($line)));

        $this->post('/api/v1/attendance/imports', ['file' => attendanceLogUpload($contents)], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.rows_unmatched', 1);
    });

    it('is forbidden without attendance.manage, before validation', function (Role $role) {
        actingAsUser(userWithRoleList($role));

        $this->postJson('/api/v1/attendance/imports', [])->assertForbidden();
    })->with(nonManagerRoles());

    it('requires authentication', function () {
        $this->postJson('/api/v1/attendance/imports', [])->assertUnauthorized();
    });
});

describe('GET attendance/imports', function () {
    it('lists batches newest first, paginated', function () {
        $this->travelTo('2026-11-20 10:00:00');
        $old = AttendanceImportBatch::factory()->create(['file_name' => 'old.dat']);
        $this->travelTo('2026-11-21 10:00:00');
        $new = AttendanceImportBatch::factory()->create(['file_name' => 'new.csv', 'format' => 'csv', 'rows_total' => 5, 'rows_imported' => 5]);
        actingAsUser(userWithRoleList(Role::Hr));

        $this->getJson('/api/v1/attendance/imports?per_page=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.id', $new->id)
            ->assertJsonPath('data.0.rows_imported', 5)
            ->assertJsonStructure(['data' => [['id', 'file_name', 'format', 'rows_total', 'rows_imported', 'rows_duplicate', 'rows_unmatched', 'rows_invalid', 'imported_by_user_id', 'created_at']]]);

        $this->getJson('/api/v1/attendance/imports?page=2&per_page=1')->assertJsonPath('data.0.id', $old->id);
        $this->getJson('/api/v1/attendance/imports?per_page=101')->assertUnprocessable();
    });

    it('shows one batch with its stored invalid lines', function () {
        $batch = AttendanceImportBatch::factory()->create(['rows_invalid' => 1, 'invalid_lines' => [['line' => 4, 'reason' => 'columns']]]);
        actingAsUser(userWithRoleList(Role::Hr));

        $this->getJson("/api/v1/attendance/imports/{$batch->id}", ['Accept-Language' => 'en'])
            ->assertOk()
            ->assertJsonPath('data.rows_invalid', 1)
            ->assertJsonPath('data.invalid_lines', [['line' => 4, 'reason' => 'columns', 'message' => 'The line does not have the expected columns.']]);
        $this->getJson('/api/v1/attendance/imports/'.Str::uuid7())->assertNotFound();
    });

    it('is forbidden without attendance.manage', function (Role $role) {
        $batch = AttendanceImportBatch::factory()->create();
        actingAsUser(userWithRoleList($role));

        $this->getJson('/api/v1/attendance/imports')->assertForbidden();
        $this->getJson("/api/v1/attendance/imports/{$batch->id}")->assertForbidden();
        $this->getJson('/api/v1/attendance/imports/'.Str::uuid7())->assertForbidden(); // permission before existence
    })->with(nonManagerRoles());

    it('requires authentication', function () {
        $this->getJson('/api/v1/attendance/imports')->assertUnauthorized();
        $this->getJson('/api/v1/attendance/imports/'.Str::uuid7())->assertUnauthorized();
    });
});
