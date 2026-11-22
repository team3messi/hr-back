<?php

declare(strict_types=1);

use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;
use Modules\Store\Models\ItemRequest;

require_once dirname(__DIR__, 2).'/Security/Exports/ExportsSupport.php';

beforeEach(function () {
    $this->travelTo('2026-11-22 10:00:00');
    $this->x = expWorld();
    $this->w = $this->x->w;
});

/** @return array<string, array<string, mixed>> */
function dashOf(User $user): array
{
    Sanctum::actingAs($user->fresh());

    return collect((array) test()->getJson('/api/v1/dashboard')->assertOk()->json('data.widgets'))->keyBy('key')->all();
}

function dashTotal(User $user, string $link): int
{
    Sanctum::actingAs($user->fresh());

    return (int) test()->getJson($link)->assertOk()->json('meta.total');
}

it('gives every grouped entry the total of its own link, as the viewer', function () {
    $hr = $this->w->hr;
    foreach (['hr' => $hr, 'ceo' => $this->w->ceo, 'employee' => $this->w->employee] as $label => $user) {
        foreach (dashOf($user) as $widget) {
            if ($widget['kind'] !== 'grouped' || $widget['key'] === 'complaint_monthly_counts') {
                continue;
            }
            foreach ($widget['value'] as $entry) {
                expect($entry['value'])->toBe(dashTotal($user, $entry['link']), "{$label} {$widget['key']} {$entry['key']}");
            }
        }
    }
});

it('lists each key once for several account types, and nothing for an account without an employee record', function () {
    $sk = $this->x->sk;
    $sk->assignRole('hr');
    $keys = array_keys(dashOf($sk));

    expect($keys)->toContain('low_stock', 'ready_to_hand_over', 'quarantined_punches')
        ->and(count($keys))->toBe(count(array_unique($keys)))
        ->and(dashOf($this->w->sysadmin))->toBe([]);
});

it('caches per user for 60 seconds, and a role change is served fresh at once', function () {
    $employee = $this->w->employee;
    $before = dashOf($employee)['my_pending_requests']['value'];
    $items = collect($before)->firstWhere('key', 'item_requests')['value'];

    ItemRequest::factory()->create(['employee_id' => $employee->employee_id, 'reason' => 'second']);
    expect(collect(dashOf($employee)['my_pending_requests']['value'])->firstWhere('key', 'item_requests')['value'])->toBe($items) // cached
        ->and(collect(dashOf($this->w->colleague)['my_pending_requests']['value'])->firstWhere('key', 'item_requests')['value'])->toBe(0); // per user

    $this->travel(61)->seconds();
    expect(collect(dashOf($employee)['my_pending_requests']['value'])->firstWhere('key', 'item_requests')['value'])->toBe($items + 1);

    $employee->assignRole('storekeeper');
    expect(dashOf($employee))->toHaveKey('ready_to_hand_over');
});

it('shows the own numbers only as values, with no link, and no leave type or salary', function () {
    $widgets = dashOf($this->w->itManager);
    Sanctum::actingAs($this->w->itManager->fresh());
    $body = (string) $this->getJson('/api/v1/dashboard')->getContent();

    expect($widgets['my_leave_balance']['kind'])->toBe('value')->and($widgets['my_leave_balance'])->not->toHaveKey('link')
        ->and($widgets['my_attendance_today'])->not->toHaveKey('link')
        ->and($body)->not->toContain($this->x->sick->id)->not->toContain('salary');
});
