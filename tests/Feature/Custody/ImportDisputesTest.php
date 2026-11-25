<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Store\Models\StoreItem;

require_once __DIR__.'/../Store/StoreHelpers.php';
require_once __DIR__.'/../Employees/Support/helpers.php';

/*
| Imported-custody disputes (SI-D3 / SI-D4, H-04). The import itself (upload and confirm) is simulated: real
| handovers through the API, then tagged with an applied store_imports row, as the confirm step leaves them.
*/

function idAs(User $u): void
{
    app('auth')->forgetGuards();
    Sanctum::actingAs($u->fresh());
}

/**
 * An applied import by $importer whose handovers are $lines ([recipient_type, recipient_id, item]).
 *
 * @param  list<array{0: string, 1: string, 2: StoreItem}>  $lines
 */
function idImport(User $importer, User $keeper, array $lines): string
{
    $id = (string) Str::uuid7();
    DB::table('store_imports')->insert([
        'id' => $id, 'uploaded_by_user_id' => $importer->id, 'file_name' => 'store.xlsx', 'file_size' => 1000,
        'status' => 'applied', 'applied_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    foreach ($lines as [$type, $recipient, $item]) {
        idAs($keeper);
        $handover = test()->postJson('/api/v1/handovers', ['recipient_type' => $type, 'recipient_id' => $recipient, 'reason' => 'Imported', 'lines' => [['item_id' => $item->id, 'quantity' => 1]]])
            ->assertCreated()->json('data.id');
        DB::table('handovers')->where('id', $handover)->update(['store_import_id' => $id, 'acknowledged_on_paper' => true]);
    }

    return $id;
}

/** @return list<string> open custody of an employee, or of a department */
function idOpen(?string $employeeId, ?string $departmentId = null): array
{
    return DB::table('custody_records')->where('status', 'open')
        ->when($employeeId !== null, fn ($q) => $q->where('holder_employee_id', $employeeId))
        ->when($departmentId !== null, fn ($q) => $q->where('holder_department_id', $departmentId))
        ->orderBy('id')->pluck('id')->all();
}

function idDispute(User $u, string $import, array $ids, string $reason = 'Not mine'): TestResponse
{
    idAs($u);

    return test()->postJson('/api/v1/custody/import-disputes', ['import_id' => $import, 'custody_record_ids' => $ids, 'reason' => $reason]);
}

function idDecide(User $u, string $dispute, string $verb, array $body = []): TestResponse
{
    idAs($u);

    return test()->postJson("/api/v1/custody/import-disputes/{$dispute}/{$verb}", ['note' => 'Checked', ...$body]);
}

beforeEach(function () {
    $this->travelTo('2026-11-20 10:00:00');
    $this->s = stSetup();
    $this->s['ceo'] = userWithRoles([Role::Ceo]);
    $this->s['deputy'] = userWithRoles([Role::DeputyCeo]);
    $this->s['sysadmin'] = userWithRoles([Role::SystemAdmin], withEmployee: false);
    $this->s['outsider'] = userWithRoles();
    $this->chair = StoreItem::factory()->returnable()->create();
    $this->desk = StoreItem::factory()->returnable()->create();
    stStock($this->chair, '10');
    stStock($this->desk, '10');
    $this->import = idImport($this->s['hr'], $this->s['keeper'], [
        ['employee', $this->s['employee']->id, $this->chair],
        ['employee', $this->s['employee']->id, $this->desk],
        ['employee', (string) $this->s['admin']->employee_id, $this->chair],
        ['department', $this->s['department']->id, $this->desk],
    ]);
});

it('accepts a dispute of one\'s own imported lines only, once per summary, within 14 days', function () {
    $mine = idOpen($this->s['employee']->id);
    $admins = idOpen($this->s['admin']->employee_id);
    $department = idOpen(null, $this->s['department']->id);

    idDispute($this->s['user'], $this->import, $admins)->assertUnprocessable()->assertJsonValidationErrors('custody_record_ids');
    idDispute($this->s['user'], $this->import, [$mine[0], $admins[0]])->assertUnprocessable()->assertJsonValidationErrors('custody_record_ids');
    idDispute($this->s['user'], (string) Str::uuid7(), $mine)->assertUnprocessable()->assertJsonValidationErrors('import_id');
    idDispute($this->s['sysadmin'], $this->import, $mine)->assertUnprocessable();
    // The department head disputes the department's custody, never mixed with their own.
    idDispute($this->s['user'], $this->import, $department)->assertUnprocessable();

    // A custody handed over outside the import is never disputable here.
    idAs($this->s['keeper']);
    $this->postJson('/api/v1/handovers', ['recipient_type' => 'employee', 'recipient_id' => $this->s['employee']->id, 'reason' => 'x', 'lines' => [['item_id' => $this->chair->id, 'quantity' => 1]]])->assertCreated();
    $direct = array_values(array_diff(idOpen($this->s['employee']->id), $mine));
    idDispute($this->s['user'], $this->import, $direct)->assertUnprocessable();

    idDispute($this->s['user'], $this->import, [$mine[0]], 'Only the chair')->assertCreated()
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.holder_type', 'employee')
        ->assertJsonPath('data.lines.0.custody_record_id', $mine[0])
        ->assertJsonPath('data.abilities', ['reject' => false, 'uphold' => false]);
    idDispute($this->s['user'], $this->import, [$mine[1]])->assertUnprocessable()->assertJsonValidationErrors('import_id');
    idDispute($this->s['managerUser'], $this->import, $department)->assertCreated()->assertJsonPath('data.holder_type', 'department');

    $this->travelTo('2026-12-04 10:01:00'); // 14 days and a minute after the import
    idDispute($this->s['admin'], $this->import, $admins)->assertUnprocessable()->assertJsonValidationErrors('import_id');
});

it('lets only an eligible decider decide: never the importer, a party or an executive while an HR member may', function () {
    $dispute = (string) idDispute($this->s['user'], $this->import, idOpen($this->s['employee']->id))->json('data.id');

    expect(DB::table('notifications')->where('notifiable_id', $this->s['admin']->id)->where('data', 'like', '%custody_import_dispute_submitted%')->count())->toBe(1)
        ->and(DB::table('notifications')->where('notifiable_id', $this->s['hr']->id)->where('data', 'like', '%custody_import_dispute_submitted%')->count())->toBe(0, 'the importer is not a decider');

    idDecide($this->s['hr'], $dispute, 'reject')->assertForbidden();
    idDecide($this->s['user'], $dispute, 'reject')->assertForbidden();
    foreach (['keeper', 'managerUser', 'ceo', 'deputy', 'sysadmin', 'outsider'] as $who) {
        idDecide($this->s[$who], $dispute, 'reject')->assertNotFound();
    }
    idDecide($this->s['admin'], $dispute, 'reject', ['note' => ''])->assertUnprocessable()->assertJsonValidationErrors('note');

    idAs($this->s['admin']);
    $this->getJson("/api/v1/custody/import-disputes/{$dispute}")->assertOk()->assertJsonPath('data.abilities', ['reject' => true, 'uphold' => true]);
    idDecide($this->s['admin'], $dispute, 'reject')->assertOk()
        ->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.decided_by.id', $this->s['admin']->id)
        ->assertJsonPath('data.abilities', ['reject' => false, 'uphold' => false]);
    idDecide($this->s['admin'], $dispute, 'uphold', ['action' => 'close'])->assertUnprocessable()->assertJsonValidationErrors('dispute');

    expect(idOpen($this->s['employee']->id))->toHaveCount(2, 'a rejected dispute keeps the custody')
        ->and(DB::table('notifications')->where('notifiable_id', $this->s['user']->id)->where('data', 'like', '%custody_import_dispute_rejected%')->count())->toBe(1);
});

it('sends an HR member\'s own dispute to another HR member, else to the CEO / Deputy (H-04)', function () {
    // admin disputes its own chair; hr imported it: no HR member may decide → the CEO / Deputy.
    $dispute = (string) idDispute($this->s['admin'], $this->import, idOpen($this->s['admin']->employee_id))->json('data.id');

    idDecide($this->s['admin'], $dispute, 'reject')->assertForbidden();
    idDecide($this->s['hr'], $dispute, 'reject')->assertForbidden();
    expect(DB::table('notifications')->where('notifiable_id', $this->s['ceo']->id)->where('data', 'like', '%custody_import_dispute_submitted%')->count())->toBe(1);
    idAs($this->s['deputy']);
    $this->getJson('/api/v1/custody/import-disputes')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.abilities.reject', true);

    // A third HR member appears: the executives step back (404, no longer theirs to see).
    $third = userWithRoles([Role::Hr]);
    idDecide($this->s['ceo'], $dispute, 'reject')->assertNotFound();
    idDecide($third, $dispute, 'reject')->assertOk();
    idAs($this->s['ceo']);
    $this->getJson('/api/v1/custody/import-disputes')->assertOk()->assertJsonCount(0, 'data');
});

it('upholds with close (stock back, custody returned) or transfer (to the right holder), all audited', function () {
    $mine = idOpen($this->s['employee']->id);
    $dispute = (string) idDispute($this->s['user'], $this->import, $mine)->json('data.id');
    $chair = (float) $this->chair->fresh()->current_stock;
    $desk = (float) $this->desk->fresh()->current_stock;

    idDecide($this->s['admin'], $dispute, 'uphold', ['action' => 'nope'])->assertUnprocessable()->assertJsonValidationErrors('action');
    idDecide($this->s['admin'], $dispute, 'uphold', ['action' => 'close'])->assertOk()
        ->assertJsonPath('data.status', 'upheld')
        ->assertJsonPath('data.lines.0.action', 'close')->assertJsonPath('data.lines.0.custody_status', 'returned');
    expect(idOpen($this->s['employee']->id))->toBe([])
        ->and((float) $this->chair->fresh()->current_stock)->toBe($chair + 1)
        ->and((float) $this->desk->fresh()->current_stock)->toBe($desk + 1)
        ->and(DB::table('custody_records')->whereIn('id', $mine)->pluck('close_reason')->every(fn ($r) => str_contains((string) $r, 'Checked')))->toBeTrue()
        ->and(DB::table('notifications')->where('notifiable_id', $this->s['user']->id)->where('data', 'like', '%custody_import_dispute_upheld%')->count())->toBe(1);

    $department = idOpen(null, $this->s['department']->id);
    $deptDispute = (string) idDispute($this->s['managerUser'], $this->import, $department)->json('data.id');
    idDecide($this->s['admin'], $deptDispute, 'uphold', ['action' => 'transfer'])->assertUnprocessable()->assertJsonValidationErrors(['holder_type', 'holder_id']);
    idDecide($this->s['admin'], $deptDispute, 'uphold', ['action' => 'transfer', 'holder_type' => 'employee', 'holder_id' => strtoupper($this->s['manager']->id)])->assertOk()
        ->assertJsonPath('data.lines.0.action', 'transfer')->assertJsonPath('data.lines.0.custody_status', 'transferred');
    expect(DB::table('custody_records')->where('item_id', $this->desk->id)->where('status', 'open')->where('holder_employee_id', $this->s['manager']->id)->exists())->toBeTrue();

    $actions = DB::table('audit_logs')->whereIn('subject_id', [$dispute, $deptDispute])->orderBy('id')->get(['action', 'actor_user_id']);
    expect($actions->pluck('action')->all())->toBe(['custody_import.disputed', 'custody_import.dispute_upheld', 'custody_import.disputed', 'custody_import.dispute_upheld'])
        ->and($actions->pluck('actor_user_id')->all())->toBe([$this->s['user']->id, $this->s['admin']->id, $this->s['managerUser']->id, $this->s['admin']->id]);
});

it('lists disputes scoped first: HR all, everyone else their own; filters only narrow; others get 404', function () {
    $own = (string) idDispute($this->s['user'], $this->import, idOpen($this->s['employee']->id))->json('data.id');
    $dept = (string) idDispute($this->s['managerUser'], $this->import, idOpen(null, $this->s['department']->id))->json('data.id');
    idDecide($this->s['admin'], $dept, 'reject')->assertOk();

    idAs($this->s['admin']);
    $this->getJson('/api/v1/custody/import-disputes')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.id', $own);
    $this->getJson('/api/v1/custody/import-disputes?status=rejected')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $dept);
    $this->getJson('/api/v1/custody/import-disputes?status=bogus')->assertUnprocessable();

    idAs($this->s['user']);
    $this->getJson('/api/v1/custody/import-disputes')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $own);
    $this->getJson('/api/v1/custody/import-disputes?status=rejected')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/api/v1/custody/import-disputes/{$dept}")->assertNotFound();
    $this->getJson('/api/v1/custody/import-disputes/'.strtoupper($own))->assertOk();

    foreach (['outsider', 'sysadmin', 'keeper', 'ceo'] as $who) {
        idAs($this->s[$who]);
        $this->getJson('/api/v1/custody/import-disputes')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/custody/import-disputes/{$own}")->assertNotFound();
    }
});
