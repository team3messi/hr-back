<?php

declare(strict_types=1);

/*
 * V29: approvals belong to HR. The chain editor refuses a CEO or Deputy CEO step (422 with its own message), and the
 * seeded chains of the five request types contain none.
 */

use Database\Seeders\LeaveSetupSeeder;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Workflow\Enums\RequestType;
use Modules\Workflow\Models\ApprovalChain;
use Tests\Feature\Workflow\Support\World;

beforeEach(function () {
    $this->w = World::build();
});

it('refuses a ceo or deputy_ceo step with the V29 message, in a mixed chain too, and changes nothing', function (string $role) {
    $chain = ApprovalChain::query()->where('request_type', 'leave')->sole();
    $before = DB::table('approval_chain_steps')->where('approval_chain_id', $chain->id)->pluck('approver_role', 'position')->all();
    Sanctum::actingAs($this->w->admin);

    $r = $this->withHeaders(['Accept-Language' => 'en'])->putJson("/api/v1/approval-chains/{$chain->id}/steps", ['steps' => [
        ['approver_kind' => 'department_manager', 'label_ar' => 'المدير'],
        ['approver_kind' => 'role', 'approver_role' => 'hr', 'label_ar' => 'الموارد'],
        ['approver_kind' => 'role', 'approver_role' => $role, 'label_ar' => 'x'],
    ]])->assertUnprocessable();

    expect($r->json('errors')['steps.2.approver_role'][0] ?? null)->toBe(__('workflow.chain_role_not_allowed', [], 'en'))
        ->and(DB::table('approval_chain_steps')->where('approval_chain_id', $chain->id)->pluck('approver_role', 'position')->all())->toBe($before);
})->with(['ceo', 'deputy_ceo']);

it('seeds the five request-type chains without any ceo or deputy_ceo step (and re-seeding keeps it so)', function () {
    $this->seed(LeaveSetupSeeder::class);
    $types = DB::table('approval_chains')->pluck('request_type')->sort()->values()->all();
    $expected = array_map(fn (RequestType $t): string => $t->value, RequestType::cases());
    sort($expected);

    expect($types)->toBe($expected)
        ->and(DB::table('approval_chain_steps')->whereIn('approver_role', ['ceo', 'deputy_ceo'])->exists())->toBeFalse();
});
