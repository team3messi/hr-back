<?php

declare(strict_types=1);

/*
| Custody clearance. The security spec is tests/Security/Clearance/ClearanceSpecTest.php;
| these cover the module's own rules around it.
*/

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Modules\Clearance\Enums\ClearanceItemKind;
use Modules\Clearance\Models\Clearance;
use Modules\Clearance\Models\ClearanceItem;
use Modules\Clearance\Services\ClearanceItems;
use Modules\Custody\Actions\TransferCustody;
use Modules\Custody\Enums\CustodyStatus;
use Modules\Custody\Enums\HolderType;
use Modules\Custody\Models\CustodyRecord;
use Modules\Employees\Actions\TerminateEmployee;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Notifications\Notifications\InAppNotification;
use Modules\Performance\Models\EmployeeEvaluation;
use Modules\Store\Models\ItemRequest;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

require_once dirname(__DIR__).'/Custody/CustodyFixtures.php';

function clrtTerminate(User $actor, Employee $employee): void
{
    Sanctum::actingAs($actor->fresh());
    test()->postJson("/api/v1/employees/{$employee->id}/terminate", ['terminated_at' => '2026-11-22', 'termination_reason' => 'Restructuring'])->assertSuccessful();
}

function clrtOf(Employee $employee): Clearance
{
    return Clearance::query()->where('employee_id', $employee->id)->firstOrFail();
}

beforeEach(function () {
    $this->travelTo('2026-11-22 10:00:00');
    Storage::fake('local');
    $this->w = CoreWorld::build();
    $this->subject = $this->w->employee->employee;
});

it('opens one clearance per termination, with a pending item per open personal custody only', function () {
    $mine = makeCustody($this->subject);
    makeCustody($this->w->it->refresh()); // department custody: not the employee's
    makeCustody($this->w->colleague->employee);

    clrtTerminate($this->w->hr, $this->subject);

    $clearance = clrtOf($this->subject);
    expect($clearance->status->value)->toBe('open')
        ->and($clearance->items->map(fn (ClearanceItem $i) => [$i->kind->value, $i->subject_id, $i->status->value])->all())
        ->toBe([['custody_record', $mine->id, 'pending']]);

    app(ClearanceItems::class)->open($this->subject->id); // idempotent
    expect(Clearance::query()->count())->toBe(1)->and(ClearanceItem::query()->count())->toBe(1);
});

it('recordDone: opens the clearance when needed, is idempotent, and is a no-op for an active employee', function () {
    $request = ItemRequest::factory()->create(['employee_id' => $this->w->colleague->employee_id]);
    app(ClearanceItems::class)->recordDone($this->w->colleague->employee_id, ClearanceItemKind::ItemRequest, $request);
    expect(Clearance::query()->count())->toBe(0);

    clrtTerminate($this->w->hr, $this->subject);
    $own = ItemRequest::factory()->create(['employee_id' => $this->subject->id]);
    app(ClearanceItems::class)->recordDone($this->subject->id, ClearanceItemKind::ItemRequest, $own);
    app(ClearanceItems::class)->recordDone($this->subject->id, ClearanceItemKind::ItemRequest, $own);

    $items = ClearanceItem::query()->where('subject_id', $own->id)->get();
    expect($items)->toHaveCount(1)
        ->and($items[0]->status->value)->toBe('done')
        ->and($items[0]->note)->toBe(__('clearance.end_of_service'));
});

it('a custody transferred away from the former employee completes its item', function () {
    $record = makeCustody($this->subject, '1');
    clrtTerminate($this->w->hr, $this->subject);

    $storekeeper = CoreWorld::user($this->w->ops, ['storekeeper']);
    app(TransferCustody::class)->handle($record, HolderType::Employee, $this->w->colleague->employee_id, $this->w->colleague->employee_id, $storekeeper, null);

    expect($record->refresh()->status)->toBe(CustodyStatus::Transferred)
        ->and(ClearanceItem::query()->where('subject_id', $record->id)->firstOrFail()->status->value)->toBe('done');
});

it('a new custody of a terminated employee WITHOUT a clearance never opens one', function () {
    $other = $this->w->colleague->employee;
    $other->forceFill(['status' => 'terminated', 'terminated_at' => '2026-11-01'])->save();

    makeCustody($other->fresh(), '1');

    expect(Clearance::query()->where('employee_id', $other->id)->exists())->toBeFalse();
});

it('HR never sees its own clearance (404); the CEO falls back only when no other HR member is active', function () {
    $hrMember = $this->w->admin;
    Sanctum::actingAs($this->w->ceo->fresh());
    app(TerminateEmployee::class)->handle($hrMember->employee, '2026-11-22', 'Restructuring', $this->w->ceo->fresh());
    $clearance = clrtOf($hrMember->employee->fresh());

    Sanctum::actingAs($this->w->ceo->fresh());
    $this->getJson('/api/v1/clearances')->assertForbidden();

    $this->w->hr->forceFill(['is_active' => false])->save();
    Sanctum::actingAs($this->w->ceo->fresh());
    expect(collect($this->getJson('/api/v1/clearances')->assertOk()->json('data'))->pluck('id')->all())->toBe([$clearance->id]);
    $this->getJson("/api/v1/clearances/{$clearance->id}")->assertOk()->assertJsonPath('data.abilities.add_item', true);
});

it('an HR member\'s own clearance answers 404 to them', function () {
    $hr = $this->w->hr;
    $clearance = Clearance::query()->create([
        'employee_id' => $hr->employee_id, 'terminated_at' => '2026-11-22', 'status' => 'open', 'opened_at' => now(),
    ]);

    Sanctum::actingAs($hr->fresh());
    $this->getJson("/api/v1/clearances/{$clearance->id}")->assertNotFound();
    $this->postJson("/api/v1/clearances/{$clearance->id}/items", ['title' => 'Key'])->assertNotFound();
    expect(collect($this->getJson('/api/v1/clearances')->assertOk()->json('data'))->pluck('id')->all())->not->toContain($clearance->id);
});

it('resolve: not_applicable works, a resolved item is 422, and a complete clearance refuses a second certificate', function () {
    clrtTerminate($this->w->hr, $this->subject);
    $clearance = clrtOf($this->subject);
    Sanctum::actingAs($this->w->hr->fresh());
    $id = $this->postJson("/api/v1/clearances/{$clearance->id}/items", ['title' => 'Office key'])->assertCreated()->json('data.id');

    $this->postJson("/api/v1/clearances/{$clearance->id}/items/{$id}/resolve", ['status' => 'written_off'])->assertUnprocessable();
    $this->postJson("/api/v1/clearances/{$clearance->id}/items/{$id}/resolve", ['status' => 'not_applicable'])->assertOk()->assertJsonPath('data.status', 'not_applicable');
    $this->postJson("/api/v1/clearances/{$clearance->id}/items/{$id}/resolve", ['status' => 'done'])->assertUnprocessable();

    $this->postJson("/api/v1/clearances/{$clearance->id}/certificate")->assertCreated()->assertJsonPath('data.status', 'complete');
    $this->postJson("/api/v1/clearances/{$clearance->id}/certificate")->assertUnprocessable();
    $this->getJson("/api/v1/clearances/{$clearance->id}")->assertJsonPath('data.abilities.issue_certificate', false);
});

it('reissues the certificate of a complete clearance: a new one supersedes the old, the clearance stays complete, nobody is told again', function () {
    clrtTerminate($this->w->hr, $this->subject);
    $clearance = clrtOf($this->subject);
    Sanctum::actingAs($this->w->hr->fresh());

    // Not complete yet: nothing to reissue.
    $this->postJson("/api/v1/clearances/{$clearance->id}/certificate/reissue")->assertUnprocessable();

    $this->postJson("/api/v1/clearances/{$clearance->id}/certificate")->assertCreated();
    $this->getJson("/api/v1/clearances/{$clearance->id}")->assertJsonPath('data.abilities.reissue_certificate', true);

    $before = DB::table('notifications')->count();
    $this->postJson("/api/v1/clearances/{$clearance->id}/certificate/reissue")->assertCreated()
        ->assertJsonPath('data.status', 'complete')->assertJsonCount(2, 'data.certificates');

    $certificates = DB::table('clearance_certificates')->where('clearance_id', $clearance->id)->orderBy('issued_at')->get();
    expect($certificates)->toHaveCount(2)
        ->and($certificates[1]->supersedes_id)->toBe($certificates[0]->id)
        ->and($certificates[1]->document_id)->not->toBe($certificates[0]->document_id)
        ->and(DB::table('notifications')->count())->toBe($before);

    // Somebody who may not act on it does not even see it.
    Sanctum::actingAs($this->w->colleague);
    $this->postJson("/api/v1/clearances/{$clearance->id}/certificate/reissue")->assertNotFound();
});

it('an item of another clearance is 404 on resolve', function () {
    clrtTerminate($this->w->hr, $this->subject);
    clrtTerminate($this->w->hr, $this->w->colleague->employee);
    $a = clrtOf($this->subject);
    $b = clrtOf($this->w->colleague->employee);
    Sanctum::actingAs($this->w->hr->fresh());
    $item = $this->postJson("/api/v1/clearances/{$b->id}/items", ['title' => 'Key'])->json('data.id');

    $this->postJson("/api/v1/clearances/{$a->id}/items/{$item}/resolve", ['status' => 'done'])->assertNotFound();
});

it('the certificate is archived as a hidden-from-managers document with the escaped name; notifications skip the subject', function () {
    $this->subject->forceFill(['full_name_ar' => '<b>Injected</b> name'])->save();
    Notification::fake();
    clrtTerminate($this->w->hr, $this->subject);
    $clearance = clrtOf($this->subject);
    Sanctum::actingAs($this->w->hr->fresh());
    $this->postJson("/api/v1/clearances/{$clearance->id}/certificate")->assertCreated();

    $doc = DB::table('employee_documents')->where('employee_id', $this->subject->id)->first();
    $type = DB::table('document_types')->where('id', $doc->document_type_id)->first();
    expect($type->code)->toBe('clearance_certificate')->and($type->visible_to_manager)->toBeFalse()
        ->and(Storage::disk('local')->get($doc->file_path))->toStartWith('%PDF');

    Notification::assertSentTo($this->w->admin->fresh(), InAppNotification::class);
    Notification::assertNotSentTo($this->w->hr->fresh(), InAppNotification::class, fn ($n) => false);
    Notification::assertNothingSentTo($this->w->employee->fresh());
});

it('the custody item of a returned record cannot be closed by hand; abilities say so', function () {
    makeCustody($this->subject, '1');
    clrtTerminate($this->w->hr, $this->subject);
    $clearance = clrtOf($this->subject);
    $custody = $clearance->items->first();

    Sanctum::actingAs($this->w->hr->fresh());
    $this->getJson("/api/v1/employees/{$this->subject->id}/clearance")->assertOk()
        ->assertJsonPath('data.items.0.abilities.resolve', false)
        ->assertJsonPath('data.abilities.issue_certificate', false);
    $this->postJson("/api/v1/clearances/{$clearance->id}/items/{$custody->id}/resolve", ['status' => 'done'])->assertUnprocessable();
    expect(CustodyRecord::query()->find($custody->subject_id)?->status)->toBe(CustodyStatus::Open);
});

it('a draft evaluation reassigned to the former employee gets a pending item, closed when HR reassigns it', function () {
    $evaluation = EmployeeEvaluation::factory()->create([
        'employee_id' => $this->w->colleague->employee_id, 'department_id' => $this->w->it->id,
        'evaluator_employee_id' => $this->subject->id, 'evaluated_by_administration' => false,
    ]);
    EmployeeEvaluation::factory()->submitted()->create(['cycle_id' => $evaluation->cycle_id, 'evaluator_employee_id' => $this->subject->id, 'evaluated_by_administration' => false]);
    clrtTerminate($this->w->hr, $this->subject);
    $items = clrtOf($this->subject)->items->where('kind', ClearanceItemKind::EvaluationAsEvaluator)->values();
    expect($items)->toHaveCount(1)->and($items[0]->subject_id)->toBe($evaluation->id);

    $evaluation->refresh()->forceFill(['evaluator_employee_id' => $this->w->itManager->employee_id])->save();
    expect($items[0]->refresh()->status->value)->toBe('done');
});

it('clearance:remind: every N working days while incomplete, once per due day, never after completion', function () {
    Notification::fake();
    clrtTerminate($this->w->hr, $this->subject); // Sunday 22 Nov; Friday is the weekend
    $clearance = clrtOf($this->subject);
    $count = fn (): int => collect(Notification::sent($this->w->admin->fresh(), InAppNotification::class))
        ->filter(fn (InAppNotification $n): bool => $n->message->kind === 'clearance_reminder')->count();

    $this->travelTo('2026-11-24 09:00:00');
    $this->artisan('clearance:remind')->assertSuccessful();
    expect($count())->toBe(0);

    $this->travelTo('2026-11-25 09:00:00'); // 3 working days after the 22nd
    $this->artisan('clearance:remind')->assertSuccessful();
    $this->artisan('clearance:remind')->assertSuccessful();
    expect($count())->toBe(1)->and(Notification::sent($this->w->employee->fresh(), InAppNotification::class))->toHaveCount(0);

    Sanctum::actingAs($this->w->hr->fresh());
    $this->postJson("/api/v1/clearances/{$clearance->id}/certificate")->assertCreated();
    $this->travelTo('2026-12-10 09:00:00');
    $this->artisan('clearance:remind')->assertSuccessful();
    expect($count())->toBe(1);
});

it('names the former employee in the request language', function () {
    $this->subject->update(['full_name_ar' => 'سيف كاظم', 'full_name_en' => 'Saif Kadhim']);
    clrtTerminate($this->w->hr, $this->subject->fresh());
    $clearance = clrtOf($this->subject->fresh());

    Sanctum::actingAs($this->w->hr->fresh());
    $this->withHeader('Accept-Language', 'en')->getJson("/api/v1/clearances/{$clearance->id}")->assertOk()->assertJsonPath('data.employee_name', 'Saif Kadhim');
    $this->withHeader('Accept-Language', 'ar')->getJson('/api/v1/clearances')->assertOk()->assertJsonPath('data.0.employee_name', 'سيف كاظم');
});
