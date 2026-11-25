<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (final security review, part A, 2026-11-25; severity LOW). Rule A.18 / M-1: a record the viewer may not
 * open answers 404, exactly like an unknown id, so a refusal never confirms that it exists. Commit 9d2f75d moved
 * GET handovers/{id} to 404, but its sub-resources GET handovers/{id}/print and GET handovers/{id}/print-link still
 * call Gate::authorize('view') and answer 403 for a hidden handover (404 for an unknown id): an existence oracle.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;
use Modules\Store\Enums\RecipientType;
use Modules\Store\Models\StoreItem;
use Modules\Store\Services\HandoverService;

require_once dirname(__DIR__, 2).'/Feature/Store/StoreHelpers.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-25 10:00:00');
    $this->s = stSetup();
    $paper = StoreItem::factory()->create(['name_ar' => 'ورق']);
    stStock($paper, '10');
    $this->handover = app(HandoverService::class)->direct(RecipientType::Employee, $this->s['employee']->id, null, [['item_id' => $paper->id, 'quantity' => '2', 'unit_ids' => []]], $this->s['keeper'], 'Kit', null);
    // An outsider: an ordinary employee of another department (no store / custody permission, not the recipient).
    $this->outsider = userWithRoles(employee: Employee::factory()->inDepartment(Department::factory()->create())->create());
});

it('RA-1: print and print-link of a hidden handover answer 404 like an unknown id (never 403)', function (string $suffix) {
    Sanctum::actingAs($this->outsider);

    expect($this->getJson("/api/v1/handovers/{$this->handover->id}")->status())->toBe(404, 'setup: the handover is not hidden from the outsider');

    $unknown = $this->getJson('/api/v1/handovers/'.Str::uuid7()->toString().$suffix)->status();
    $hidden = $this->getJson("/api/v1/handovers/{$this->handover->id}{$suffix}")->status();

    expect($unknown)->toBe(404, "setup: an unknown id on {$suffix} answered {$unknown}")
        ->and($hidden)->toBe(404, "RA-1: a hidden handover on {$suffix} answered {$hidden} (an unknown one 404): its existence leaks");
})->with(['/print', '/print-link']);
