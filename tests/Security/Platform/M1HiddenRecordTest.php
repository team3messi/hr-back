<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (Phase 10, owner decision M-1, PHASE_10_PLAN §6b "Owner decisions on the auditor's review").
 * A flag depends ONLY on data the viewer can already see; when the endpoint then refuses because of a HIDDEN record (a
 * pending termination, an open warning, a restricted leave type…), a viewer who may not know about it gets a GENERIC
 * 422 message with no mention of the hidden record.
 * (1) Flags: a department head's abilities on two otherwise identical pending leave requests of two subordinates are
 *     identical, although one subordinate has a warning case the head can't see (recorded by HR, not recommended by
 *     this head) and is accused in a complaint the head doesn't handle.
 * (2) Message: a head submitting leave on behalf of a subordinate over a day already covered by the subordinate's SICK
 *     leave (type hidden from managers, H-17) gets a 422 whose text names neither the type nor its id.
 */

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

require_once dirname(__DIR__, 2).'/Feature/Leave/Support/helpers.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    Storage::fake('local');
    lvSetup();
    $this->travelTo('2026-11-19 10:00:00');
    $this->t = lvTeam();
    $this->second = lvEmployee(['department_id' => $this->t['department']->id]);
    $this->secondUser = w2User(employee: $this->second);
});

it('M-1 (1): a head\'s flags on a subordinate\'s record never depend on a record the head can\'t see', function () {
    $submit = function ($user): string {
        Sanctum::actingAs($user);

        return (string) $this->postJson('/api/v1/leave-requests', ['leave_type_id' => lvType('annual')->id, 'starts_on' => '2026-11-25', 'ends_on' => '2026-11-25'])
            ->assertCreated()->json('data.id');
    };
    $a = $submit($this->t['user']);
    $b = $submit($this->secondUser);

    // Hidden from the head: a warning case HR opened about the second subordinate.
    Sanctum::actingAs($this->t['hr']);
    $this->post('/api/v1/warnings', ['employee_id' => $this->second->id, 'incident_date' => '2026-11-18', 'description' => 'Hidden case',
        'attachments' => [UploadedFile::fake()->createWithContent('e.pdf', "%PDF-1.4\nx\n%%EOF")]], ['Accept' => 'application/json'])->assertCreated();

    Sanctum::actingAs($this->t['managerUser']);
    $flagsA = $this->getJson("/api/v1/leave-requests/{$a}")->assertOk()->json('data.abilities');
    $flagsB = $this->getJson("/api/v1/leave-requests/{$b}")->assertOk()->json('data.abilities');
    expect($flagsA)->toBeArray('M-1: no abilities on the leave resource')->not->toBeEmpty()
        ->and($flagsB)->toBe($flagsA, 'M-1: the head\'s flags differ because of a hidden warning case');
});

it('M-1 (2) guard: a refusal caused by a hidden restricted leave never names it', function () {
    $sick = lvType('sick');
    lvRequest($this->t['employee'], $sick, ['2026-11-22']);

    Sanctum::actingAs($this->t['managerUser']);
    $r = $this->postJson('/api/v1/leave-requests', ['employee_id' => $this->t['employee']->id, 'leave_type_id' => lvType('annual')->id, 'starts_on' => '2026-11-22', 'ends_on' => '2026-11-22']);
    expect($r->status())->toBe(422);
    $text = (string) json_encode($r->json(), JSON_UNESCAPED_UNICODE);
    foreach (array_filter([$sick->id, $sick->code, $sick->name_ar, $sick->name_en]) as $needle) {
        expect(str_contains($text, (string) $needle))->toBeFalse("M-1: the refusal names the hidden leave type ({$needle})");
    }
});
