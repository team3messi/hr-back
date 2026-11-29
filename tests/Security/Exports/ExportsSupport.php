<?php

declare(strict_types=1);

/*
 * Shared fixture + helpers for the export specs (the decisions / the API contract (docs/DECISIONS.md)). Not a test file (no *Test suffix):
 * required by the tests in tests/Security/Exports/. Functions are prefixed `exp`.
 *
 * World (on top of CoreWorld: GM ⊃ IT, HRD is_admin_hr, OPS):
 * viewers: employee (IT), dept_head (itManager, IT), hr, ceo, deputy, storekeeper (new, OPS), sysadmin (no employee)
 * data: approved sick (restricted) leave of `employee` with a reason marker; annual leave of colleague and opsWorker;
 * attendance days 18–19 Nov for employee + colleague; an active contract (1 Jan – 31 Dec 2026) for every person
 * with a distinct salary when the F6 column exists; item requests of employee and opsWorker; custody of employee,
 * opsWorker and the IT department; a circular published by itManager to IT (acknowledgment required).
 *
 * contract notes (contract silent):
 * - the downloaded xlsx has ONE sheet; row 1 is the header row (column titles in the viewer's language); every other
 * row is a data row. Nested lists (e.g. team balances) may be flattened to several rows: ids are compared as the set
 * of DISTINCT values of the id column, which is located by value (headers are translated).
 * - the GET signed url answers with the file body (streamed or BinaryFileResponse).
 */

use Carbon\CarbonImmutable;
use Database\Seeders\LeaveSetupSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Modules\Attendance\Models\AttendanceDay;
use Modules\Calendar\Models\ScheduleAssignment;
use Modules\Calendar\Models\WorkSchedule;
use Modules\Employees\Models\Contract;
use Modules\Identity\Models\User;
use Modules\Notifications\Notifications\EmailNotification;
use Modules\Notifications\Notifications\InAppNotification;
use Modules\Store\Models\ItemRequest;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Reader\XLSX\Reader;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

require_once dirname(__DIR__, 2).'/Feature/Leave/Support/helpers.php';
require_once dirname(__DIR__, 2).'/Feature/Custody/CustodyFixtures.php';

if (! function_exists('expWorld')) {
    /** The 7 account types of the plan's matrices. */
    define('EXP_VIEWERS', ['employee', 'dept_head', 'hr', 'ceo', 'deputy', 'storekeeper', 'sysadmin']);

    /** The list keys of the API contract (docs/DECISIONS.md): the first 13, plus the 18 of V50. */
    define('EXP_LIST_KEYS', [
        'employees', 'attendance_daily', 'attendance_monthly', 'leave_requests', 'leave_balances', 'contracts', 'requests',
        'item_requests', 'custody_employee', 'custody_department', 'evaluation_summaries', 'department_reports',
        'circular_acknowledgments',
        'trainings', 'warnings', 'memos', 'circulars', 'thank_you_letters', 'fault_reports', 'administrative_needs',
        'termination_requests', 'clearances', 'contract_renewals', 'evaluations', 'store_items', 'handovers',
        'custody_records', 'custody_returns', 'inventory_counts', 'holidays', 'departments',
    ]);

    function expWorld(): stdClass
    {
        Storage::fake('local');
        $w = CoreWorld::build();
        test()->seed(LeaveSetupSeeder::class);
        $schedule = WorkSchedule::factory()->withHours()->create();
        ScheduleAssignment::factory()->create(['work_schedule_id' => $schedule->id, 'effective_from' => '2000-01-01']);

        $x = new stdClass;
        $x->w = $w;
        $x->sk = CoreWorld::user($w->ops, ['storekeeper']);
        $x->viewers = [
            'employee' => $w->employee, 'dept_head' => $w->itManager, 'hr' => $w->hr, 'ceo' => $w->ceo,
            'deputy' => $w->deputy, 'storekeeper' => $x->sk, 'sysadmin' => $w->sysadmin,
        ];
        $x->sick = lvType('sick');
        $x->reasonMarker = 'EXPREASONMARK sick note';

        // Leave: the employee's restricted (sick) leave with a reason; annual leave of a colleague and of OPS.
        $sickLeave = lvRequest($w->employee->employee, $x->sick, ['2026-11-10']);
        $sickLeave->forceFill(['reason' => $x->reasonMarker])->save();
        lvRequest($w->colleague->employee, lvType('annual'), ['2026-11-11']);
        lvRequest($w->opsWorker->employee, lvType('annual'), ['2026-11-12']);

        // Attendance days.
        foreach ([$w->employee, $w->colleague] as $u) {
            foreach (['2026-11-18', '2026-11-19'] as $d) {
                AttendanceDay::query()->where('employee_id', $u->employee_id)->whereDate('date', $d)->delete(); // a leave may have computed it already
                AttendanceDay::factory()->create([
                    'employee_id' => $u->employee_id, 'date' => $d,
                    'scheduled_start' => "{$d} 08:00:00", 'scheduled_end' => "{$d} 16:00:00",
                    'first_in' => "{$d} 08:00:00", 'last_out' => "{$d} 16:00:00",
                ]);
            }
        }

        // Contracts (+ salary once F6 exists): distinct 7-digit amounts, never substrings of each other.
        $x->salary = [];
        $people = [$w->employee, $w->colleague, $w->opsWorker, $w->itManager, $w->gmManager, $w->hr, $w->hrStaff, $w->admin, $w->ceo, $w->deputy, $x->sk];
        foreach ($people as $i => $u) {
            $contract = Contract::factory()->create([
                'employee_id' => $u->employee_id, 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'notes' => 'contract note',
            ]);
            $amount = (string) (7310001 + $i * 1013);
            $x->salary[$u->employee_id] = $amount;
            if (Schema::hasColumn('contracts', 'salary')) {
                $contract->forceFill(['salary' => $amount.'.00'])->save();
            }
        }

        // Store / custody.
        ItemRequest::factory()->create(['employee_id' => $w->employee->employee_id, 'reason' => 'item for employee']);
        ItemRequest::factory()->create(['employee_id' => $w->opsWorker->employee_id, 'reason' => 'item for ops']);
        makeCustody($w->employee->employee);
        makeCustody($w->opsWorker->employee);
        makeCustody($w->it->refresh());

        // A circular of IT (published by its manager through the API that exists today).
        Sanctum::actingAs($w->itManager);
        $r = test()->postJson('/api/v1/circulars', [
            'scope' => 'department', 'department_id' => $w->it->id, 'requires_acknowledgment' => true,
            'title' => 'Export circular', 'body' => 'Body text',
        ]);
        expect($r->status())->toBe(201, 'setup: circular publish failed: '.$r->getContent());
        $x->circularId = (string) $r->json('data.id');
        Sanctum::actingAs($w->employee);
        test()->postJson("/api/v1/circulars/{$x->circularId}/acknowledge");

        return $x;
    }

    function expViewer(stdClass $x, string $viewer): User
    {
        return $x->viewers[$viewer]->fresh();
    }

    /**
     * The list endpoint behind each export case (the exports decision: "the same list Action").
     * Each case: [list key, filters(x, viewer user), api path(filters) → [path, query], row key(row) → ?string].
     * contract notes (mapping where the API contract (docs/DECISIONS.md) names only the key): see the comment on each case.
     *
     * @return array<string, array{0: string, 1: Closure, 2: Closure, 3: Closure}>
     */
    function expCases(): array
    {
        $default = fn (array $r): ?string => $r['id'] ?? ($r['employee']['id'] ?? ($r['employee_id'] ?? null));
        $employeeKey = fn (array $r): ?string => $r['employee']['id'] ?? ($r['employee_id'] ?? null);

        return [
            'employees' => ['employees', fn ($x, $u) => [], fn ($f) => ['employees', $f], $default],
            // Contract note: attendance_daily with department_id+date = GET attendance/department.
            'attendance_daily (department day)' => ['attendance_daily', fn ($x, $u) => ['department_id' => $x->w->it->id, 'date' => '2026-11-19'],
                fn ($f) => ['attendance/department', $f], $employeeKey],
            // Contract note: attendance_daily with employee_id+from+to = GET employees/{id}/attendance (rows keyed by date).
            'attendance_daily (one employee)' => ['attendance_daily', fn ($x, $u) => ['employee_id' => $x->w->employee->employee_id, 'from' => '2026-11-17', 'to' => '2026-11-20'],
                fn ($f) => ["employees/{$f['employee_id']}/attendance", array_diff_key($f, ['employee_id' => 1])], fn (array $r): ?string => $r['date'] ?? null],
            // Contract note: attendance_monthly = GET attendance/monthly (department; the department total row has no employee id).
            'attendance_monthly' => ['attendance_monthly', fn ($x, $u) => ['department_id' => $x->w->it->id, 'year' => 2026, 'month' => 11],
                fn ($f) => ['attendance/monthly', $f], $employeeKey],
            'leave_requests' => ['leave_requests', fn ($x, $u) => [], fn ($f) => ['leave-requests', $f], $default],
            'leave_balances (team)' => ['leave_balances', fn ($x, $u) => [], fn ($f) => ['leave-balances', $f], $employeeKey],
            // Contract note: leave_balances with employee_id = GET employees/{id}/leave-balances (rows keyed by leave type).
            'leave_balances (one employee)' => ['leave_balances', fn ($x, $u) => ['employee_id' => $x->w->employee->employee_id],
                fn ($f) => ["employees/{$f['employee_id']}/leave-balances", []], fn (array $r): ?string => $r['leave_type']['id'] ?? null],
            // F5: GET contracts (HR only).
            'contracts (all)' => ['contracts', fn ($x, $u) => [], fn ($f) => ['contracts', $f], $default],
            // Contract note: contracts with employee_id = GET employees/{id}/contracts.
            'contracts (employee)' => ['contracts', fn ($x, $u) => ['employee_id' => $x->w->employee->employee_id],
                fn ($f) => ["employees/{$f['employee_id']}/contracts", []], $default],
            'contracts (own, C5)' => ['contracts', fn ($x, $u) => $u->employee_id === null ? ['employee_id' => $x->w->employee->employee_id] : ['employee_id' => $u->employee_id],
                fn ($f) => ["employees/{$f['employee_id']}/contracts", []], $default],
            // F2 feed.
            'requests (mine)' => ['requests', fn ($x, $u) => ['scope' => 'mine'], fn ($f) => ['requests/feed', $f], $default],
            'requests (team)' => ['requests', fn ($x, $u) => ['scope' => 'team'], fn ($f) => ['requests/feed', $f], $default],
            'item_requests' => ['item_requests', fn ($x, $u) => [], fn ($f) => ['item-requests', $f], $default],
            // Contract note: custody_employee with employee_id = GET employees/{id}/custody.
            'custody_employee' => ['custody_employee', fn ($x, $u) => ['employee_id' => $x->w->employee->employee_id],
                fn ($f) => ["employees/{$f['employee_id']}/custody", []], $default],
            // Contract note: custody_department with department_id = GET departments/{id}/custody.
            'custody_department' => ['custody_department', fn ($x, $u) => ['department_id' => $x->w->it->id],
                fn ($f) => ["departments/{$f['department_id']}/custody", []], $default],
            // Contract note: evaluation_summaries with employee_id + year = GET employees/{id}/evaluations/summary.
            'evaluation_summaries' => ['evaluation_summaries', fn ($x, $u) => ['employee_id' => $x->w->employee->employee_id, 'year' => 2026],
                fn ($f) => ["employees/{$f['employee_id']}/evaluations/summary", ['year' => $f['year']]], $employeeKey],
            'department_reports' => ['department_reports', fn ($x, $u) => [], fn ($f) => ['department-reports', $f], $default],
            // Contract note: circular_acknowledgments with circular_id = GET circulars/{id}/recipients.
            'circular_acknowledgments' => ['circular_acknowledgments', fn ($x, $u) => ['circular_id' => $x->circularId],
                fn ($f) => ["circulars/{$f['circular_id']}/recipients", []], $employeeKey],
        ];
    }

    /**
     * Calls the list API as $user, walking every page (per_page=100; length-aware or cursor pagination).
     *
     * @return array{status: int, rows: list<array<string, mixed>>, body: string}
     */
    function expApi(User $user, string $path, array $query): array
    {
        Sanctum::actingAs($user);
        $rows = [];
        $bodies = '';
        $page = 1;
        $cursor = null;
        $status = 0;
        for ($guard = 0; $guard < 50; $guard++) {
            $q = [...$query, 'per_page' => 100];
            if ($cursor === null) {
                $q['page'] = $page;
            } else {
                $q['cursor'] = $cursor;
            }
            $r = test()->getJson('/api/v1/'.$path.'?'.http_build_query($q));
            $status = $r->status();
            if ($status !== 200) {
                return ['status' => $status, 'rows' => [], 'body' => (string) $r->getContent()];
            }
            $decoded = $r->json();
            $bodies .= json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $data = $decoded['data'] ?? null;
            if (is_array($data)) {
                $rows = [...$rows, ...(array_is_list($data) ? $data : (isset($data['employees']) && is_array($data['employees']) ? $data['employees'] : [$data]))];
            }
            $next = $decoded['meta']['next_cursor'] ?? null;
            if (is_string($next) && $next !== '') {
                $cursor = $next;

                continue;
            }
            if (($decoded['meta']['last_page'] ?? 1) > $page && $cursor === null) {
                $page++;

                continue;
            }
            break;
        }

        return ['status' => $status, 'rows' => $rows, 'body' => $bodies];
    }

    function expPost(User $user, string $list, array $filters, string $format = 'xlsx'): TestResponse
    {
        Sanctum::actingAs($user);

        return test()->postJson('/api/v1/exports', ['list' => $list, 'format' => $format, 'filters' => (object) $filters]);
    }

    /** POST → 202 {data:{id,status:queued}} → GET exports/{id} done. Returns the export id. */
    function expRun(User $user, string $list, array $filters, string $format = 'xlsx'): string
    {
        $r = expPost($user, $list, $filters, $format);
        expect($r->status())->toBe(202, "EXP: POST exports {$list} → 202 expected, got {$r->status()}: ".$r->getContent());
        expect($r->json('data.status'))->toBe('queued');
        $id = (string) $r->json('data.id');
        expect($id)->not->toBe('');

        Sanctum::actingAs($user);
        $show = test()->getJson("/api/v1/exports/{$id}");
        expect($show->status())->toBe(200, 'EXP: GET exports/{id}: '.$show->getContent());
        expect($show->json('data.status'))->toBe('done', 'EXP: the (sync-queued) export is not done: '.$show->getContent());

        return $id;
    }

    /** download-link as $user → {url, expires_at}. */
    function expLink(User $user, string $id): TestResponse
    {
        Sanctum::actingAs($user);

        return test()->getJson("/api/v1/exports/{$id}/download-link");
    }

    /** GETs a signed url (no JSON accept header, it is a file). */
    function expFetch(string $url): TestResponse
    {
        return test()->get($url);
    }

    /** The body of a file response. */
    function expBody(TestResponse $r): string
    {
        $base = $r->baseResponse;
        if ($base instanceof StreamedResponse) {
            return (string) $r->streamedContent();
        }
        if ($base instanceof BinaryFileResponse) {
            return (string) file_get_contents($base->getFile()->getPathname());
        }

        return (string) $r->getContent();
    }

    /** Requests the link and downloads the file as $user; returns the local path of the xlsx. */
    function expDownload(User $user, string $id): string
    {
        $link = expLink($user, $id);
        expect($link->status())->toBe(200, 'EXP: download-link: '.$link->getContent());
        expect($link->json('data.url') ?? $link->json('url'))->toBeString();
        $url = (string) ($link->json('data.url') ?? $link->json('url'));
        $file = expFetch($url);
        expect($file->status())->toBe(200, 'EXP: signed file: '.$file->status());
        $path = tempnam(sys_get_temp_dir(), 'exp').'.xlsx';
        file_put_contents($path, expBody($file));

        return $path;
    }

    function expLinkUrl(TestResponse $link): string
    {
        return (string) ($link->json('data.url') ?? $link->json('url'));
    }

    /** @return list<list<Cell>> rows of the first sheet (cells re-indexed densely by column index) */
    function expCells(string $path): array
    {
        $reader = new Reader;
        $reader->open($path);
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->cells;
            }
            break;
        }
        $reader->close();

        return $rows;
    }

    /** A cell value as comparable text: dates Y-m-d (or ISO when they carry a time), integral floats without ".0". */
    function expNorm(mixed $v): string
    {
        if ($v instanceof DateTimeInterface) {
            $c = CarbonImmutable::instance($v);

            return $c->format('H:i:s') === '00:00:00' ? $c->toDateString() : $c->toIso8601String();
        }
        if (is_float($v)) {
            return floor($v) === $v && abs($v) < 1e15 ? (string) (int) $v : (string) $v;
        }
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }

        return $v === null ? '' : (string) $v;
    }

    /** The text of a cell with the formula-guard quote removed (for value comparisons only). */
    function expText(Cell $cell): string
    {
        $s = expNorm($cell->getValue());
        if (str_starts_with($s, "'") && strlen($s) > 1 && in_array($s[1], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return substr($s, 1);
        }

        return $s;
    }

    /** @return list<list<string>> data rows (header excluded) as texts, by column index */
    function expDataRows(string $path): array
    {
        $rows = expCells($path);
        array_shift($rows);
        $out = [];
        foreach ($rows as $cells) {
            $texts = [];
            foreach ($cells as $i => $cell) {
                $texts[$i] = expText($cell);
            }
            if (array_filter($texts, fn (string $t): bool => $t !== '') !== []) {
                $out[] = $texts;
            }
        }

        return $out;
    }

    /** Every cell text of the file (header included), one string, for "absent" checks. */
    function expAllText(string $path): string
    {
        $all = [];
        foreach (expCells($path) as $cells) {
            foreach ($cells as $cell) {
                $all[] = expNorm($cell->getValue());
            }
        }

        return implode("\x1F", $all);
    }

    /** No cell of the file is a formula (reader view and raw sheet XML). */
    function expAssertNoFormula(string $path): void
    {
        foreach (expCells($path) as $cells) {
            foreach ($cells as $cell) {
                expect($cell)->not->toBeInstanceOf(FormulaCell::class, 'EXP: a cell was written as a formula');
            }
        }
        $zip = new ZipArchive;
        expect($zip->open($path))->toBeTrue();
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (str_starts_with($name, 'xl/worksheets/')) {
                expect(preg_match('/<f[\s>]/', (string) $zip->getFromIndex($i)))->toBe(0, "EXP: {$name} holds a <f> formula element");
            }
        }
        $zip->close();
    }

    /**
     * Exported rows == list rows: the set of distinct values of one column equals the set of list row keys, and every
     * name-like value of a list row (name, full_name_ar/en, employee_number, reason, title) is a cell of that row.
     *
     * @param  list<array<string, mixed>>  $apiRows
     */
    function expAssertSameRows(string $path, array $apiRows, Closure $key, string $label): void
    {
        $data = expDataRows($path);
        $keys = array_values(array_unique(array_filter(array_map(fn (array $r) => $key($r), $apiRows), fn ($k) => is_string($k) && $k !== '')));
        sort($keys);

        if ($keys === []) {
            expect($data)->toBe([], "EXP {$label}: the list is empty for this viewer, the export has rows");

            return;
        }

        $columns = [];
        foreach ($data as $texts) {
            foreach ($texts as $i => $t) {
                if ($t !== '') {
                    $columns[$i][$t] = true;
                }
            }
        }
        $idColumn = null;
        foreach ($columns as $i => $set) {
            $values = array_keys($set);
            sort($values);
            if ($values === $keys) {
                $idColumn = $i;
                break;
            }
        }
        expect($idColumn)->not->toBeNull("EXP {$label}: no column of the export holds exactly the list's row ids ".json_encode($keys));

        foreach ($apiRows as $row) {
            $k = $key($row);
            if (! is_string($k) || $k === '') {
                continue;
            }
            $cells = [];
            foreach ($data as $texts) {
                if (($texts[$idColumn] ?? null) === $k) {
                    $cells = [...$cells, ...array_values($texts)];
                }
            }
            foreach (expNameLeaves($row) as $value) {
                expect(in_array($value, $cells, true))->toBeTrue("EXP {$label}: list value \"{$value}\" of row {$k} missing from its exported row");
            }
        }
    }

    /** @return list<string> */
    function expNameLeaves(array $row): array
    {
        $out = [];
        array_walk_recursive($row, function ($v, $k) use (&$out): void {
            if (is_string($v) && $v !== '' && in_array($k, ['name', 'full_name_ar', 'full_name_en', 'employee_number', 'reason', 'title'], true)) {
                $out[] = $v;
            }
        });

        return array_values(array_unique($out));
    }

    /** Distinct values that must never be in an export unless the list itself shows them to this viewer. */
    function expSensitiveNeedles(stdClass $x): array
    {
        return array_values(array_filter([
            $x->sick->id, $x->sick->name_ar, $x->sick->name_en, $x->reasonMarker, ...array_values($x->salary),
        ], fn ($v) => is_string($v) && $v !== ''));
    }

    /** Inserts exports rows directly (Q5 running cap); keeps only columns that exist. */
    function expInsertExportRow(User $user, string $status, array $extra = []): string
    {
        if (! Schema::hasTable('exports')) {
            test()->fail('EXP: the exports table does not exist yet (feature not built)');
        }
        $id = (string) Str::uuid();
        $row = [
            'id' => $id, 'user_id' => $user->id, 'list_key' => 'employees', 'format' => 'xlsx',
            'filters' => json_encode((object) []), 'status' => $status, 'created_at' => now(), 'updated_at' => now(),
            ...$extra,
        ];
        DB::table('exports')->insert(array_intersect_key($row, array_flip(Schema::getColumnListing('exports'))));

        return $id;
    }

    /**
     * Every notification captured by Notification::fake: [notifiable id, notification object, channels].
     *
     * @return list<array{0: string, 1: object, 2: list<string>}>
     */
    function expSentNotifications(): array
    {
        $out = [];
        foreach (Notification::sentNotifications() as $byClass) {
            foreach ($byClass as $notifiableId => $byNotification) {
                foreach ($byNotification as $entries) {
                    foreach ($entries as $entry) {
                        $out[] = [(string) $notifiableId, $entry['notification'], array_values((array) ($entry['channels'] ?? []))];
                    }
                }
            }
        }

        return $out;
    }

    /** Export notifications: requester only, in-app (database → push), never mail, no data / link in the payload. */
    function expAssertRequesterOnlyNoMail(User $requester, array $forbiddenTexts): void
    {
        $sent = expSentNotifications();
        expect($sent)->not->toBeEmpty('EXP: no export notification was sent');
        $inApp = 0;
        foreach ($sent as [$to, $notification, $channels]) {
            expect($to)->toBe($requester->id, 'EXP: an export notification went to someone else');
            expect($notification)->not->toBeInstanceOf(EmailNotification::class, 'EXP: export notification emailed');
            expect($channels)->not->toContain('mail');
            if ($notification instanceof InAppNotification) {
                $inApp++;
                $payload = json_encode([$notification->toArray($requester), $notification->message->title(), $notification->message->body(), $notification->message->urlPath], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                foreach (['signature=', '/file', 'http://', 'https://', ...$forbiddenTexts] as $needle) {
                    expect(str_contains((string) $payload, $needle))->toBeFalse("EXP: the export notification payload carries \"{$needle}\"");
                }
            }
        }
        expect($inApp)->toBeGreaterThan(0, 'EXP: no in-app (database) notification to the requester');
    }

}
