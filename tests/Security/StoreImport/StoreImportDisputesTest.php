<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (decisions SI-D3, SI-D4, the security rules, H-04, FULL tier, security review, 2026-11-23).
 * Target: tests/Security/StoreImport/. Written from the approved plan only (not from the implementation). Contract picks: StoreImportSupport.php.
 * - SI-D3: each recipient gets ONE summary notification (custody_import_summary) listing ONLY their own imported custody;
 * department custody → the department head gets it;
 * - a recipient disputes chosen lines of their own summary within 14 days (one dispute per summary); another person's
 * custody, a non-imported record, a second dispute or day 15 → refused;
 * - SI-D4: decided with custody.import_disputes.decide (HR): reject (custody stands) or uphold (close → stock back, or
 * transfer → the right holder); the employee is notified either way;
 * - separation of duties: the IMPORTER never decides disputes on rows of their import; an HR member's OWN dispute is
 * decided by another HR member, or by the CEO / Deputy only when no other HR member may (H-04); everyone else 403/404;
 * - every dispute and decision is audited.
 * Tagged: fails today (no routes).
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Store\Models\StoreItem;

require_once __DIR__.'/StoreImportSupport.php';

function sdDispute(User $u, string $importId, array $recordIds, string $reason = 'Not mine'): TestResponse
{
    siAs($u);

    return test()->postJson('/api/v1/custody/import-disputes', ['import_id' => $importId, 'custody_record_ids' => $recordIds, 'reason' => $reason]);
}

function sdDecide(User $u, string $disputeId, string $verb, array $body = []): TestResponse
{
    siAs($u);
    DB::beginTransaction();
    try {
        $r = test()->postJson("/api/v1/custody/import-disputes/{$disputeId}/{$verb}", ['note' => 'Checked', ...$body]);
        DB::commit();
    } catch (Throwable $e) {
        DB::rollBack();

        throw $e;
    }

    return $r;
}

/** @return list<string> the open imported custody record ids of an employee holder */
function sdRecords(string $employeeId): array
{
    return DB::table('custody_records')->where('holder_employee_id', $employeeId)->where('status', 'open')->pluck('id')->all();
}

/** @return string all database notifications of a user, as one string */
function sdNotices(User $u): string
{
    return (string) json_encode(DB::table('notifications')->where('notifiable_id', $u->id)->get()->all(), JSON_UNESCAPED_UNICODE);
}

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    Storage::fake('local');
    $this->travelTo('2026-11-01 09:00:00');
    $this->s = siWorld();
    $this->chair = StoreItem::factory()->returnable()->create(['name_ar' => 'كرسي مكتب']);
    $this->screen = StoreItem::factory()->returnable()->create(['name_ar' => 'شاشة عرض']);
    $this->desk = StoreItem::factory()->returnable()->create(['name_ar' => 'منضدة اجتماعات']);
    foreach ([$this->chair, $this->screen, $this->desk] as $i) {
        stStock($i, '10');
    }
    $this->travelTo('2026-11-20 10:00:00');
    // HR member `hr` imports: a chair to the employee, a screen to HR member `admin`, a desk to the department.
    $this->import = siImport($this->s['hr'], siXlsx(null, [
        siHo('كرسي مكتب', 1, (string) $this->s['employee']->full_name_ar, '', '2026-11-10'),
        siHo('شاشة عرض', 1, (string) $this->s['admin']->employee->full_name_ar, '', '2026-11-10'),
        siHo('منضدة اجتماعات', 1, '', (string) $this->s['department']->name_ar, '2026-11-10'),
    ]));
    expect(siConfirm($this->s['hr'], $this->import)->status())->toBe(200, 'setup: the import cannot be applied');
});

it('STORE-IMPORT (SI-D3): each recipient gets ONE summary listing only their own custody; the department head gets the department\'s', function () {
    $fail = [];
    $count = fn (User $u): int => DB::table('notifications')->where('notifiable_id', $u->id)->where('data', 'like', '%custody_import_summary%')->count();
    foreach (['user' => ['كرسي مكتب', ['شاشة عرض', 'منضدة اجتماعات']], 'admin' => ['شاشة عرض', ['كرسي مكتب', 'منضدة اجتماعات']], 'managerUser' => ['منضدة اجتماعات', ['شاشة عرض']]] as $who => [$own, $others]) {
        $u = $this->s[$who];
        if ($count($u) !== 1) {
            $fail[] = "{$who}: ".$count($u).' summary notifications (expected one)';
        }
        $notices = sdNotices($u);
        if (! str_contains($notices, $own)) {
            $fail[] = "{$who}: the summary does not list their own custody ({$own})";
        }
        foreach ($others as $other) {
            if (str_contains($notices, $other)) {
                $fail[] = "{$who}: the summary lists someone else's custody ({$other})";
            }
        }
    }
    expect($fail)->toBe([], "D3:\n".implode("\n", $fail));
});

it('STORE-IMPORT (SI-D3): only one\'s own imported lines, within 14 days, one dispute per summary', function () {
    $mine = sdRecords($this->s['employee']->id);
    $admins = sdRecords($this->s['admin']->employee_id);
    expect(sdDispute($this->s['user'], $this->import, $admins)->status())->toBeIn([403, 404, 422], 'D3: someone else\'s custody was disputed');
    siAs($this->s['keeper']);
    $this->postJson('/api/v1/handovers', ['recipient_type' => 'employee', 'recipient_id' => $this->s['employee']->id, 'reason' => 'Screen', 'lines' => [['item_id' => $this->chair->id, 'quantity' => 1]]])->assertCreated();
    $screenMade = array_values(array_diff(sdRecords($this->s['employee']->id), $mine));
    expect(sdDispute($this->s['user'], $this->import, $screenMade)->status())->toBeIn([403, 404, 422], 'D3: a non-imported record was disputed');
    expect(sdDispute($this->s['user'], $this->import, $mine)->status())->toBe(201, 'D3: the recipient cannot dispute their own imported line');
    expect(sdDispute($this->s['user'], $this->import, $mine, 'again')->status())->toBe(422, 'D3: a second dispute on the same summary');

    $this->travel(15)->days();
    expect(sdDispute($this->s['admin'], $this->import, $admins)->status())->toBe(422, 'D3: a dispute on day 15 was accepted');
});

it('STORE-IMPORT (SI-D4): the importer never decides; another HR member does; non-deciders are refused; reject keeps the custody; both notify the employee', function () {
    $dispute = (string) sdDispute($this->s['user'], $this->import, sdRecords($this->s['employee']->id))->json('data.id');
    foreach (['importer (hr)' => $this->s['hr'], 'keeper' => $this->s['keeper'], 'manager' => $this->s['managerUser'], 'employee' => $this->s['user'], 'sysadmin' => $this->s['sysadmin'], 'ceo (another HR exists)' => $this->s['ceo']] as $who => $u) {
        expect(sdDecide($u, $dispute, 'reject')->status())->toBeIn([403, 404], "D4: {$who} decided the dispute");
    }
    $before = DB::table('notifications')->where('notifiable_id', $this->s['user']->id)->count();
    expect(sdDecide($this->s['admin'], $dispute, 'reject')->status())->toBe(200, 'D4: another HR member cannot decide');
    expect(sdRecords($this->s['employee']->id))->not->toBeEmpty('D4: a rejected dispute closed the custody')
        ->and(DB::table('notifications')->where('notifiable_id', $this->s['user']->id)->count())->toBeGreaterThan($before, 'D4: the employee is not notified');
});

it('STORE-IMPORT (SI-D4): uphold close returns the quantity to stock; uphold transfer moves the custody to the right holder', function () {
    $dispute = (string) sdDispute($this->s['user'], $this->import, sdRecords($this->s['employee']->id))->json('data.id');
    $stock = (float) $this->chair->fresh()->current_stock;
    expect(sdDecide($this->s['admin'], $dispute, 'uphold', ['action' => 'close'])->status())->toBe(200);
    expect(sdRecords($this->s['employee']->id))->toBe([], 'D4: an upheld close left the custody open')
        ->and((float) $this->chair->fresh()->current_stock)->toBe($stock + 1, 'D4: the quantity did not go back to stock');

    $deptDispute = (string) sdDispute($this->s['managerUser'], $this->import, DB::table('custody_records')->where('holder_department_id', $this->s['department']->id)->where('status', 'open')->pluck('id')->all())->json('data.id');
    expect(sdDecide($this->s['admin'], $deptDispute, 'uphold', ['action' => 'transfer', 'holder_type' => 'employee', 'holder_id' => $this->s['manager']->id])->status())->toBe(200);
    expect(DB::table('custody_records')->where('item_id', $this->desk->id)->where('status', 'open')->value('holder_employee_id'))
        ->toBe($this->s['manager']->id, 'D4: an upheld transfer did not move the custody');
});

it('STORE-IMPORT (SI-D4, H-04): an HR member\'s own dispute goes to another HR member; with none left, the CEO / Deputy decide', function () {
    // admin disputes its own screen; hr is the importer, so no HR member may decide it → the CEO or the Deputy.
    $dispute = (string) sdDispute($this->s['admin'], $this->import, sdRecords($this->s['admin']->employee_id))->json('data.id');
    expect(sdDecide($this->s['admin'], $dispute, 'reject')->status())->toBeIn([403, 404], 'H-04: an HR member decided its own dispute')
        ->and(sdDecide($this->s['hr'], $dispute, 'reject')->status())->toBeIn([403, 404], 'D4: the importer decided');
    expect(sdDecide($this->s['ceo'], $dispute, 'reject')->status())->toBe(200, 'H-04: the CEO cannot decide although no HR member may');

    // with a third HR member, that member decides and the CEO may not
    $third = userWithRoles([Role::Hr]);
    $this->travelBack();
    $this->travelTo('2026-11-21 10:00:00');
    $again = siImport($this->s['hr'], siXlsx(null, [siHo('شاشة عرض', 1, (string) $this->s['admin']->employee->full_name_ar, '', '2026-11-12')]));
    expect(siConfirm($this->s['hr'], $again)->status())->toBe(200);
    $second = (string) sdDispute($this->s['admin'], $again, array_values(array_diff(sdRecords($this->s['admin']->employee_id), DB::table('custody_records')->whereIn('id', sdRecords($this->s['admin']->employee_id))->where('created_at', '<', '2026-11-21')->pluck('id')->all())))->json('data.id');
    expect(sdDecide($this->s['deputy'], $second, 'reject')->status())->toBeIn([403, 404], 'H-04: the Deputy decided while another HR member may')
        ->and(sdDecide($third, $second, 'reject')->status())->toBe(200);
});

it('STORE-IMPORT (audit): the dispute and its decision are audited', function () {
    $dispute = (string) sdDispute($this->s['user'], $this->import, sdRecords($this->s['employee']->id))->json('data.id');
    sdDecide($this->s['admin'], $dispute, 'reject')->assertOk();
    $rows = DB::table('audit_logs')->where(fn ($q) => $q->where('subject_id', $dispute)->orWhere('meta', 'like', '%'.$dispute.'%'))->get();
    expect($rows->pluck('actor_user_id')->unique()->sort()->values()->all())
        ->toBe(collect([$this->s['user']->id, $this->s['admin']->id])->sort()->values()->all(), 'D4: the dispute or the decision is not audited');
});
