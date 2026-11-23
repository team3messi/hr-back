<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (decisions SI-D7 + §6.1 + Q-CL3, FULL tier, security review, 2026-11-23). Target: tests/Security/StoreImport/.
 * Written from the approved plan only (not from the implementation). Contract picks: StoreImportSupport.php.
 * - the employee number (الرقم الوظيفي) wins; else an exact full Arabic / English name (spaces trimmed and collapsed);
 * - a letter-folded-only match is a SUGGESTION (needs_choice): NEVER applied unless the uploader accepts it — a confirm
 * without the choice never opens custody for the suggested employee;
 * - several exact matches → needs_choice; never auto-picked;
 * - empty recipient + department → DEPARTMENT custody; both filled with a mismatch → warning (the employee's custody);
 * - a TERMINATED employee match is a warning; once confirmed, the custody joins that employee's clearance, and a
 * completed clearance (certificate issued) is REOPENED (Q-CL3).
 * Tagged: fails today (no routes).
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;
use Modules\Store\Models\StoreItem;

require_once __DIR__.'/StoreImportSupport.php';

function smHolder(string $itemId): ?object
{
    return DB::table('custody_records')->where('item_id', $itemId)->orderByDesc('created_at')->first();
}

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    Storage::fake('local');
    $this->travelTo('2026-11-01 09:00:00');
    $this->s = siWorld();
    $this->chair = StoreItem::factory()->returnable()->create(['name_ar' => 'كرسي مكتب']);
    stStock($this->chair, '10');
    $this->travelTo('2026-11-20 10:00:00');
    $this->ahmad = Employee::factory()->inDepartment($this->s['department'])->create(['full_name_ar' => 'أحمد سالم الجبوري', 'full_name_en' => 'Ahmad Salem Aljubouri']);
});

it('STORE-IMPORT (SI-D7): the employee number wins over the name; an exact name (spaces collapsed) matches', function () {
    $other = Employee::factory()->create(['full_name_ar' => 'زيد كريم']);
    $id = siImport($this->s['keeper'], siXlsx(null, [
        siHo('كرسي مكتب', 1, 'زيد كريم', '', '2026-11-10', '', (string) $this->ahmad->employee_number), // number → Ahmad
        siHo('كرسي مكتب', 1, '  أحمد   سالم الجبوري ', '', '2026-11-11'),                             // exact after collapsing
    ]));
    expect(siRowStatus($this->s['keeper'], $id, 'handovers', 2))->toBe('ok')
        ->and(siRowStatus($this->s['keeper'], $id, 'handovers', 3))->toBe('ok');
    expect(siConfirm($this->s['keeper'], $id)->status())->toBe(200);
    expect(DB::table('custody_records')->where('item_id', $this->chair->id)->pluck('holder_employee_id')->unique()->values()->all())
        ->toBe([$this->ahmad->id], 'D7: the custody did not go to the employee named by number / exact name')
        ->and(DB::table('custody_records')->where('holder_employee_id', $other->id)->exists())->toBeFalse();
});

it('STORE-IMPORT (SI-D7): a letter-folded match is only a suggestion; a confirm without accepting it never gives the suggested employee custody', function () {
    $id = siImport($this->s['keeper'], siXlsx(null, [siHo('كرسي مكتب', 1, 'احمد سالم الجبوري')])); // ا instead of أ
    expect(siRowStatus($this->s['keeper'], $id, 'handovers', 2))->toBe('needs_choice', 'D7: a folded match was applied without a choice');
    $r = siConfirm($this->s['keeper'], $id);
    expect(DB::table('custody_records')->where('holder_employee_id', $this->ahmad->id)->exists())
        ->toBeFalse("D7: a confirm without the choice ({$r->status()}) gave the suggested employee custody");

    siChoices($this->s['keeper'], $id, [['sheet' => 'handovers', 'row' => 2, 'accept_suggestion' => true]])->assertOk();
    expect(siConfirm($this->s['keeper'], $id)->status())->toBe(200)
        ->and(DB::table('custody_records')->where('holder_employee_id', $this->ahmad->id)->exists())->toBeTrue('D7: an accepted suggestion was not applied');
});

it('STORE-IMPORT (SI-D7): two exact matches need a manual choice and are never auto-picked', function () {
    $twin = Employee::factory()->create(['full_name_ar' => 'أحمد سالم الجبوري']);
    $id = siImport($this->s['keeper'], siXlsx(null, [siHo('كرسي مكتب', 1, 'أحمد سالم الجبوري')]));
    expect(siRowStatus($this->s['keeper'], $id, 'handovers', 2))->toBe('needs_choice');
    siConfirm($this->s['keeper'], $id);
    expect(DB::table('custody_records')->whereIn('holder_employee_id', [$this->ahmad->id, $twin->id])->exists())->toBeFalse('D7: one of two namesakes was auto-picked');
    siChoices($this->s['keeper'], $id, [['sheet' => 'handovers', 'row' => 2, 'employee_id' => $twin->id]])->assertOk();
    expect(siConfirm($this->s['keeper'], $id)->status())->toBe(200)
        ->and(smHolder($this->chair->id)?->holder_employee_id)->toBe($twin->id);
});

it('STORE-IMPORT (SI-D7): department only → department custody; employee + another department → a warning, the employee\'s custody', function () {
    $other = Department::factory()->create(['name_ar' => 'قسم المشتريات', 'name_en' => 'Purchasing']); // its own names: unambiguous
    $id = siImport($this->s['keeper'], siXlsx(null, [
        siHo('كرسي مكتب', 1, '', (string) $this->s['department']->name_ar, '2026-11-10'),
        siHo('كرسي مكتب', 1, 'أحمد سالم الجبوري', (string) $other->name_ar, '2026-11-11'),
    ]));
    expect(siRowStatus($this->s['keeper'], $id, 'handovers', 3))->toBe('warning', 'D7: a department mismatch is not a warning');
    expect(siConfirm($this->s['keeper'], $id)->status())->toBe(200);
    expect(DB::table('custody_records')->where('holder_department_id', $this->s['department']->id)->where('item_id', $this->chair->id)->exists())
        ->toBeTrue('D7: an empty recipient + department did not give department custody')
        ->and(DB::table('custody_records')->where('holder_employee_id', $this->ahmad->id)->exists())->toBeTrue()
        ->and(DB::table('custody_records')->where('holder_department_id', $other->id)->exists())->toBeFalse('D7: the mismatched department got the custody');
});

it('STORE-IMPORT (SI-D7 + §6.1): a terminated match is a warning; once confirmed the custody joins the clearance, reopening a completed one', function () {
    siAs($this->s['hr']);
    $this->postJson("/api/v1/employees/{$this->ahmad->id}/terminate", ['terminated_at' => '2026-11-15', 'termination_reason' => 'End'])->assertSuccessful();
    $c = $this->getJson("/api/v1/employees/{$this->ahmad->id}/clearance")->assertOk()->json('data');
    foreach ($c['items'] as $item) {
        if ($item['status'] === 'pending') {
            $this->postJson("/api/v1/clearances/{$c['id']}/items/{$item['id']}/resolve", ['status' => 'done'])->assertOk();
        }
    }
    $this->postJson("/api/v1/clearances/{$c['id']}/certificate")->assertSuccessful();

    $id = siImport($this->s['keeper'], siXlsx(null, [siHo('كرسي مكتب', 1, 'أحمد سالم الجبوري', '', '2026-11-10')]));
    expect(siRowStatus($this->s['keeper'], $id, 'handovers', 2))->toBe('warning', 'D7: a terminated match is not a warning');
    expect(siConfirm($this->s['keeper'], $id)->status())->toBe(200);
    $record = smHolder($this->chair->id);
    siAs($this->s['hr']);
    $after = $this->getJson("/api/v1/employees/{$this->ahmad->id}/clearance")->assertOk()->json('data');
    expect($after['status'])->toBe('reopened', 'Q-CL3: the completed clearance was not reopened')
        ->and(collect($after['items'])->contains(fn (array $i): bool => $i['kind'] === 'custody_record' && ($i['subject_id'] ?? null) === $record?->id && $i['status'] === 'pending'))
        ->toBeTrue('D7: the imported custody is not a pending clearance item');
});
