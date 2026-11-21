<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\Attendance\Enums\PunchSource;
use Modules\Attendance\Events\PunchesRecorded;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Attendance\Services\FingerprintLock;
use Modules\Attendance\Services\PunchRecorder;
use Modules\Employees\Models\Employee;
use Modules\Shared\Support\FingerprintId;

// Device punches are checked against the correction window (G-04): the clock sits on the punches' day.
beforeEach(fn () => $this->travelTo('2026-11-22 18:00:00'));

it('stores machine punches, matches employees by fingerprint ID, ignores duplicates and keeps unknown IDs unmatched', function () {
    Event::fake([PunchesRecorded::class]);
    $employee = Employee::factory()->create(['fingerprint_id' => '1001']);
    $at = CarbonImmutable::parse('2026-11-22 08:03:00');

    $punches = [
        ['fingerprint_id' => '1001', 'punched_at' => $at],
        ['fingerprint_id' => '1001', 'punched_at' => $at],                       // duplicate in the same batch
        ['fingerprint_id' => '1001', 'punched_at' => $at->setTime(16, 1)],
        ['fingerprint_id' => '9999', 'punched_at' => $at->setTime(8, 30)],       // nobody has this ID
    ];

    $counts = app(PunchRecorder::class)->recordFromMachine($punches, PunchSource::Device);

    expect($counts)->toBe(['inserted' => 3, 'duplicate' => 1, 'unmatched' => 1, 'quarantined' => 0])
        ->and(AttendancePunch::query()->where('employee_id', $employee->id)->count())->toBe(2)
        ->and(AttendancePunch::query()->unmatched()->sole()->fingerprint_id)->toBe('9999');

    // Re-sending the same punches (device retry / re-import) changes nothing.
    expect(app(PunchRecorder::class)->recordFromMachine($punches, PunchSource::Import))
        ->toBe(['inserted' => 0, 'duplicate' => 4, 'unmatched' => 0, 'quarantined' => 0]);

    Event::assertDispatched(PunchesRecorded::class, fn (PunchesRecorded $e) => $e->employeeId === $employee->id && $e->dates === ['2026-11-22']);
    Event::assertDispatchedTimes(PunchesRecorded::class, 1);
});

it('ignores leading zeros of numeric fingerprint IDs but keeps alphanumeric IDs exact', function () {
    $employee = Employee::factory()->create(['fingerprint_id' => '7']);
    $at = CarbonImmutable::parse('2026-11-22 08:00:00');

    $counts = app(PunchRecorder::class)->recordFromMachine([
        ['fingerprint_id' => '0007', 'punched_at' => $at],
        ['fingerprint_id' => 'A007', 'punched_at' => $at],
    ], PunchSource::Device);

    expect($counts)->toBe(['inserted' => 2, 'duplicate' => 0, 'unmatched' => 1, 'quarantined' => 0])
        ->and(AttendancePunch::query()->where('employee_id', $employee->id)->sole()->fingerprint_id)->toBe('7')
        ->and(FingerprintId::normalize(' 000 '))->toBe('0')
        ->and(FingerprintId::normalize('0A1'))->toBe('0A1');
});

it('stores large inputs in chunks with bounded memory and few queries', function () {
    Event::fake([PunchesRecorded::class]);
    $employee = Employee::factory()->create(['fingerprint_id' => '42']);
    $start = CarbonImmutable::parse('2025-01-01 08:00:00');
    $punches = [];

    for ($i = 0; $i < 20_000; $i++) {
        $punches[] = ['fingerprint_id' => $i % 2 === 0 ? '42' : (string) (1000 + $i % 50), 'punched_at' => $start->addMinutes($i)];
    }

    DB::enableQueryLog();
    $before = memory_get_peak_usage(true);

    $counts = app(PunchRecorder::class)->recordFromMachine($punches, PunchSource::Import);

    expect($counts['inserted'])->toBe(20_000)
        ->and($counts['unmatched'])->toBe(10_000)
        ->and(count(DB::getQueryLog()))->toBeLessThan(100) // ~3 queries per 1000-punch chunk, not 20k inserts
        ->and(memory_get_peak_usage(true) - $before)->toBeLessThan(96 * 1024 * 1024)
        ->and(AttendancePunch::query()->where('employee_id', $employee->id)->count())->toBe(10_000);
});

it('takes the fingerprint locks so a concurrent link waits (lock key visible in pg_locks)', function () {
    DB::transaction(function () {
        FingerprintLock::acquire(['42', '7', '42']);

        $held = DB::scalar("SELECT count(*) FROM pg_locks WHERE locktype = 'advisory' AND pid = pg_backend_pid()");
        expect($held)->toBeLessThanOrEqual(2)->toBeGreaterThan(0);
    });
});

it('never fails a batch because of broken bytes in the raw copy', function () {
    Employee::factory()->create(['fingerprint_id' => '5']);

    $counts = app(PunchRecorder::class)->recordFromMachine([
        ['fingerprint_id' => '5', 'punched_at' => CarbonImmutable::parse('2026-11-22 08:00:00'), 'raw' => ['line' => "5\t2026-11-22 08:00:00\t\xC3\x28\x00junk"]],
    ], PunchSource::Device);

    expect($counts['inserted'])->toBe(1)
        ->and(AttendancePunch::query()->sole()->raw['line'])->toContain('2026-11-22 08:00:00')->not->toContain("\x00");
});

it('can record without dispatching so chunked callers recalculate once at the end', function () {
    Event::fake([PunchesRecorded::class]);
    $employee = Employee::factory()->create(['fingerprint_id' => '9']);

    $result = app(PunchRecorder::class)->recordWithoutDispatch([
        ['fingerprint_id' => '9', 'punched_at' => CarbonImmutable::parse('2026-11-21 08:00:00')],
        ['fingerprint_id' => '9', 'punched_at' => CarbonImmutable::parse('2026-11-22 08:00:00')],
    ], PunchSource::Import);

    Event::assertNotDispatched(PunchesRecorded::class);
    expect($result['counts']['inserted'])->toBe(2)
        ->and($result['dates'])->toBe([$employee->id => ['2026-11-21', '2026-11-22']]);
});

it('stores the same instant whatever the database session time zone is', function () {
    $employee = Employee::factory()->create(['fingerprint_id' => '31']);
    DB::statement("SET TIME ZONE 'UTC'");

    app(PunchRecorder::class)->recordFromMachine([
        ['fingerprint_id' => '31', 'punched_at' => CarbonImmutable::parse('2026-11-20 08:00:00', 'Asia/Baghdad')],
    ], PunchSource::Device);

    $stored = DB::scalar("SELECT to_char(punched_at AT TIME ZONE 'Asia/Baghdad', 'YYYY-MM-DD HH24:MI') FROM attendance_punches WHERE employee_id = ?", [$employee->id]);
    DB::statement("SET TIME ZONE 'Asia/Baghdad'");

    expect($stored)->toBe('2026-11-20 08:00');
});

it('keeps raw JSON valid with a literal backslash-u0000 and real NUL bytes', function () {
    Employee::factory()->create(['fingerprint_id' => '32']);

    $counts = app(PunchRecorder::class)->recordFromMachine([
        ['fingerprint_id' => '32', 'punched_at' => CarbonImmutable::parse('2026-11-20 08:00:00'), 'raw' => ['work_code' => 'end\u0000', 'mid' => "a\0b"]],
    ], PunchSource::Device);

    $raw = AttendancePunch::query()->sole()->raw;
    expect($counts['inserted'])->toBe(1)
        ->and($raw['work_code'])->toBe('end\u0000')
        ->and($raw['mid'])->toBe('ab');
});

it('normalizes Arabic-Indic and Persian digits and Unicode spaces', function (string $input, string $expected) {
    expect(FingerprintId::normalize($input))->toBe($expected);
})->with([
    'arabic-indic' => ['٠٠٧٧', '77'],
    'persian' => ['۷۷', '77'],
    'nbsp + zwsp + bom' => ["\u{00A0}\u{200B}0042\u{FEFF}", '42'],
    'arabic letter mark' => ["\u{061C}15", '15'],
    'alphanumeric kept' => ['A07', 'A07'],
    'all zeros' => ['000', '0'],
]);

it('normalizes fingerprint IDs on every Employee save, not only through the API', function () {
    $employee = Employee::factory()->create(['fingerprint_id' => '٠٠٧٧']);
    expect($employee->fresh()->fingerprint_id)->toBe('77');

    $employee->update(['fingerprint_id' => '  ']);
    expect($employee->fresh()->fingerprint_id)->toBeNull();
});

it('locks at most one bucket per distinct hash, never one lock per ID', function () {
    DB::transaction(function () {
        FingerprintLock::acquire(array_map('strval', range(1, 1000)));

        $held = DB::scalar("SELECT count(*) FROM pg_locks WHERE locktype = 'advisory' AND pid = pg_backend_pid()");
        expect($held)->toBeLessThanOrEqual(FingerprintLock::BUCKETS);
    });
});
