<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (owner item, LIGHT tier, security review, 2026-11-23). Target: tests/Security/Custody/.
 * CustodyRecordResource.handover gains `handed_over_by: {id, name}` (the USER who handed it over) and `handed_over_at`:
 * - same visibility as the record: whoever may open the record sees them; whoever may not sees nothing of them;
 * - every custody record has a handover line (handover_line_id is required), so "null" applies to a handover with no
 * recorded user (legacy / factory rows): handed_over_by is null there, never an error or another user;
 * - no extra query per row (N+1 guard): the employee custody list makes the same number of queries for 1 and 5
 * handed-over records.
 * Tagged: fails today (the fields do not exist).
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Modules\Custody\Models\CustodyRecord;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Store\Models\StoreItem;

require_once dirname(__DIR__, 2).'/Feature/Store/StoreHelpers.php';
require_once dirname(__DIR__, 2).'/Feature/Custody/CustodyFixtures.php';

function chbAs(User $u): void
{
    app('auth')->forgetGuards();
    Sanctum::actingAs($u->fresh());
}

/** The keeper hands $qty chairs to $employee (a direct handover); returns the new custody record ids. */
function chbHandOver(array $s, StoreItem $chair, Employee $employee, int $qty = 1): array
{
    $before = CustodyRecord::query()->pluck('id')->all();
    chbAs($s['keeper']);
    test()->postJson('/api/v1/handovers', ['recipient_type' => 'employee', 'recipient_id' => $employee->id, 'reason' => 'Kit', 'lines' => [['item_id' => $chair->id, 'quantity' => $qty]]])
        ->assertCreated();

    return CustodyRecord::query()->whereNotIn('id', $before)->pluck('id')->all();
}

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    Storage::fake('local');
    $this->travelTo('2026-11-20 10:00:00');
    $this->s = stSetup();
    $this->chair = StoreItem::factory()->returnable()->create(['name_ar' => 'كرسي']);
    stStock($this->chair, '20');
    [$this->recordId] = chbHandOver($this->s, $this->chair, $this->s['employee']);
    expect($this->recordId)->not->toBeNull('setup: the handover created no custody record');
});

it('CHB: every viewer who may open the record sees handed_over_by = the keeper and handed_over_at; others see nothing', function () {
    $fail = [];
    foreach (['holder' => $this->s['user'], 'manager' => $this->s['managerUser'], 'hr' => $this->s['hr'], 'keeper' => $this->s['keeper']] as $who => $viewer) {
        chbAs($viewer);
        $r = $this->getJson("/api/v1/custody/{$this->recordId}");
        if ($r->status() !== 200) {
            continue; // not a viewer of this record: nothing to check here
        }
        $h = (array) $r->json('data.handover');
        if (($h['handed_over_by']['id'] ?? null) !== $this->s['keeper']->id || ! is_string($h['handed_over_by']['name'] ?? null)) {
            $fail[] = "{$who}: handed_over_by = ".json_encode($h['handed_over_by'] ?? 'absent');
        }
        if (! is_string($h['handed_over_at'] ?? null)) {
            $fail[] = "{$who}: handed_over_at = ".json_encode($h['handed_over_at'] ?? 'absent');
        }
    }
    $outsider = userWithRoles(employee: Employee::factory()->create());
    chbAs($outsider);
    $r = $this->getJson("/api/v1/custody/{$this->recordId}");
    if ($r->status() === 200 || str_contains((string) $r->getContent(), $this->s['keeper']->id)) {
        $fail[] = "an outsider opened the record or read the keeper ({$r->status()})";
    }
    expect($fail)->toBe([], "CHB:\n".implode("\n", $fail));
});

it('CHB: a handover with no recorded user gives handed_over_by null (never an error, never another user)', function () {
    $legacy = makeCustody($this->s['employee'], '1'); // a factory handover: handed_over_by_user_id is null
    chbAs($this->s['hr']);
    $r = $this->getJson("/api/v1/custody/{$legacy->id}");
    expect($r->status())->toBe(200, 'CHB: a legacy record answered '.$r->status())
        ->and(array_key_exists('handed_over_by', (array) $r->json('data.handover')))->toBeTrue('CHB: handed_over_by is missing')
        ->and($r->json('data.handover.handed_over_by'))->toBeNull('CHB: a handover with no recorded user names someone');
    // and the handed-over one has the new fields (the rule is reachable)
    expect($this->getJson("/api/v1/custody/{$this->recordId}")->json('data.handover.handed_over_by.id'))->toBe($this->s['keeper']->id);
});

it('CHB (N+1): the employee custody list makes the same number of queries for 1 and 5 handed-over records', function () {
    $count = function (): int {
        chbAs($this->s['hr']);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $r = $this->getJson("/api/v1/employees/{$this->s['employee']->id}/custody?per_page=100");
        DB::disableQueryLog();
        expect($r->status())->toBe(200);
        expect($r->json('data.0.handover.handed_over_by.id'))->toBe($this->s['keeper']->id, 'setup: the list rows have no handed_over_by');

        return count(DB::getQueryLog());
    };
    $one = $count();
    foreach (range(1, 4) as $i) {
        chbHandOver($this->s, $this->chair, $this->s['employee']);
    }
    $five = $count();
    expect($five)->toBeLessThanOrEqual($one, "CHB: N+1 — {$one} queries for 1 record, {$five} for 5");
});
