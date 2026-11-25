<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Modules\Custody\Actions\SubmitInventoryCount;
use Modules\Custody\Enums\CountStatus;
use Modules\Custody\Models\CustodyReturn;
use Modules\Custody\Models\DepartmentCustodyFollower;
use Modules\Custody\Models\InventoryCount;
use Modules\Identity\Models\User;
use Modules\Store\Models\Handover;

require_once __DIR__.'/../Custody/CustodyFixtures.php';

/*
| Notifications build (2026-11-24): damaged custody returns (to the deciders, then the holder), department count
| submissions (to the reviewers) and the daily handover-acknowledgment reminder (to the receiver). Recipients follow
| each endpoint's own rule; the actor is never told about their own action.
*/

/** @return list<string> */
function cnKinds(User $user): array
{
    return DB::table('notifications')->where('notifiable_id', $user->id)->orderBy('created_at')->orderBy('id')->pluck('type')->all();
}

beforeEach(function () {
    $this->w = custodyWorld();
});

it('tells the write-off deciders about a damaged return, then the holder about the decision, never the actors', function () {
    $record = makeCustody($this->w->employee->employee, '2');

    actingAsUser($this->w->storekeeper);
    $this->postJson("/api/v1/custody/{$record->id}/return", ['quantity' => 1, 'condition' => 'damaged'])->assertSuccessful();
    $return = CustodyReturn::query()->where('custody_record_id', $record->id)->sole();

    expect(cnKinds($this->w->hr))->toContain('custody_return.awaiting_decision')
        ->and(cnKinds($this->w->admin))->toContain('custody_return.awaiting_decision')
        ->and(cnKinds($this->w->storekeeper))->not->toContain('custody_return.awaiting_decision')
        ->and(cnKinds($this->w->employee))->not->toContain('custody_return.awaiting_decision')
        ->and(cnKinds($this->w->manager))->not->toContain('custody_return.awaiting_decision');

    actingAsUser($this->w->hr);
    $this->postJson("/api/v1/custody-returns/{$return->id}/decision", ['decision' => 'written_off', 'reason' => 'Broken screen'])->assertSuccessful();

    $note = DB::table('notifications')->where('notifiable_id', $this->w->employee->id)->where('type', 'custody_return.decided')->sole();
    expect(json_decode($note->data, true)['url_path'])->toBe('/custody/employees/'.$this->w->employee->employee_id)
        ->and(cnKinds($this->w->hr))->not->toContain('custody_return.decided');
});

it('sends a decision on department custody to the follow-up person and the department head', function () {
    DepartmentCustodyFollower::query()->create(['department_id' => $this->w->it->id, 'employee_id' => $this->w->colleague->employee_id, 'appointed_at' => now()]);
    $record = makeCustody($this->w->it, '1');

    actingAsUser($this->w->storekeeper);
    $this->postJson("/api/v1/custody/{$record->id}/return", ['quantity' => 1, 'condition' => 'damaged'])->assertSuccessful();
    $return = CustodyReturn::query()->where('custody_record_id', $record->id)->sole();

    actingAsUser($this->w->admin);
    $this->postJson("/api/v1/custody-returns/{$return->id}/decision", ['decision' => 'repaired', 'reason' => 'Fixed'])->assertSuccessful();

    expect(cnKinds($this->w->colleague))->toContain('custody_return.decided')
        ->and(cnKinds($this->w->manager))->toContain('custody_return.decided')
        ->and(cnKinds($this->w->employee))->not->toContain('custody_return.decided');
});

it('sends no damaged-return notice for a good return', function () {
    $record = makeCustody($this->w->employee->employee, '1');

    actingAsUser($this->w->storekeeper);
    $this->postJson("/api/v1/custody/{$record->id}/return", ['quantity' => 1, 'condition' => 'good'])->assertSuccessful();

    expect(cnKinds($this->w->hr))->not->toContain('custody_return.awaiting_decision');
});

it('tells the reviewers that a department count was submitted, never whoever counted', function () {
    $count = InventoryCount::factory()->create(['department_id' => $this->w->it->id, 'status' => CountStatus::Open]);

    DB::transaction(fn () => app(SubmitInventoryCount::class)->handle($count, $this->w->manager, null));

    $note = DB::table('notifications')->where('notifiable_id', $this->w->hr->id)->where('type', 'inventory_count.submitted')->sole();
    expect(json_decode($note->data, true)['url_path'])->toBe('/custody/counts/'.$count->id)
        ->and(cnKinds($this->w->admin))->toContain('inventory_count.submitted')
        ->and(cnKinds($this->w->manager))->not->toContain('inventory_count.submitted')
        ->and(cnKinds($this->w->employee))->not->toContain('inventory_count.submitted');
});

it('reminds the receiver of an unacknowledged handover after 2 days, at most once a day', function () {
    $due = Handover::factory()->create(['received_by_employee_id' => $this->w->employee->employee_id, 'handed_over_at' => now()->subDays(3), 'acknowledged_at' => null]);
    $fresh = Handover::factory()->create(['received_by_employee_id' => $this->w->employee->employee_id, 'handed_over_at' => now()->subDay(), 'acknowledged_at' => null]);
    $paper = Handover::factory()->create(['received_by_employee_id' => $this->w->colleague->employee_id, 'handed_over_at' => now()->subDays(5), 'acknowledged_at' => null, 'acknowledged_on_paper' => true]);
    $done = Handover::factory()->create(['received_by_employee_id' => $this->w->colleague->employee_id, 'handed_over_at' => now()->subDays(5), 'acknowledged_at' => now()->subDays(4)]);

    $this->artisan('store:handover-reminders')->assertSuccessful();
    $this->artisan('store:handover-reminders')->assertSuccessful();

    $reminders = fn (User $u) => DB::table('notifications')->where('notifiable_id', $u->id)->where('type', 'handover_reminder.due')->get();
    expect($reminders($this->w->employee))->toHaveCount(1)
        ->and(json_decode($reminders($this->w->employee)->first()->data, true)['url_path'])->toBe('/store/handovers/'.$due->id)
        ->and($reminders($this->w->colleague))->toHaveCount(0);

    // The next day: $due again, and $fresh (now 2 days old) for the first time.
    $this->travel(1)->days();
    $this->artisan('store:handover-reminders')->assertSuccessful();
    $subjects = collect($reminders($this->w->employee))->map(fn ($n) => json_decode($n->data, true)['subject_id'])->all();

    expect($subjects)->toHaveCount(3)
        ->and(array_count_values($subjects)[$due->id])->toBe(2)
        ->and(array_count_values($subjects)[$fresh->id])->toBe(1)
        ->and($subjects)->not->toContain($paper->id)->not->toContain($done->id);
});
