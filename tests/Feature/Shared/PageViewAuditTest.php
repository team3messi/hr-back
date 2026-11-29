<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;
use Modules\Shared\Actions\RecordPageView;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;

beforeEach(fn () => $this->seed(RolesAndPermissionsSeeder::class));

function pvEmployee(): User
{
    return tap(User::factory()->forEmployee()->create())->assignRole('employee');
}

it('records the page a signed-in user opened, without the query string or fragment', function () {
    $user = pvEmployee();
    Sanctum::actingAs($user);

    $this->postJson('/api/v1/page-views', ['path' => '/employees/0195f3b0-0000-7000-8000-000000000001/?tab=salary#top'])->assertNoContent();

    $entry = AuditLog::query()->where('action', AuditAction::PageViewed)->sole();
    expect($entry->actor_user_id)->toBe($user->id)
        ->and($entry->meta)->toBe(['path' => '/employees/0195f3b0-0000-7000-8000-000000000001'])
        ->and($entry->ip_address)->not->toBeNull();
});

it('keeps only the area of a page about complaints (never which complaint)', function (string $path, string $kept) {
    Sanctum::actingAs(pvEmployee());

    $this->postJson('/api/v1/page-views', ['path' => $path])->assertNoContent();

    $entry = AuditLog::query()->where('action', AuditAction::PageViewed)->sole();
    expect($entry->meta)->toBe(['path' => $kept])
        ->and(json_encode($entry->meta))->not->toContain('0195f3b0');
})->with([
    ['/complaints/0195f3b0-0000-7000-8000-000000000009', '/complaints'],
    ['/complaints', '/complaints'],
    ['/complaint-oversight/0195f3b0-0000-7000-8000-000000000009?x=1', '/complaint-oversight'],
    ['/complaint-access-logs/0195f3b0', '/complaint-access-logs'],
]);

it('normalises the path (root, trailing slash, long paths)', function () {
    expect(RecordPageView::normalize('/'))->toBe('/')
        ->and(RecordPageView::normalize('/store/requests/'))->toBe('/store/requests')
        ->and(RecordPageView::normalize('/complaints-not-really'))->toBe('/complaints-not-really')
        ->and(mb_strlen(RecordPageView::normalize('/'.str_repeat('a', 400))))->toBe(300);
});

it('needs a signed-in account and a plain path', function () {
    $this->postJson('/api/v1/page-views', ['path' => '/employees'])->assertUnauthorized();

    Sanctum::actingAs(pvEmployee());
    foreach (['', 'employees', '/with space', '/'.str_repeat('a', 600)] as $bad) {
        $this->postJson('/api/v1/page-views', ['path' => $bad])->assertUnprocessable()->assertJsonValidationErrors('path');
    }
    $this->postJson('/api/v1/page-views', [])->assertUnprocessable();
    expect(AuditLog::query()->where('action', AuditAction::PageViewed)->count())->toBe(0);
});

it('shows page views to the audit readers, filtered by action, with a label', function () {
    $employee = pvEmployee();
    Sanctum::actingAs($employee);
    $this->postJson('/api/v1/page-views', ['path' => '/store/requests'])->assertNoContent();
    $this->getJson('/api/v1/audit-logs')->assertForbidden();

    Sanctum::actingAs(tap(User::factory()->create())->assignRole('system_admin'));
    $rows = $this->getJson('/api/v1/audit-logs?action=page_viewed')->assertOk()->json('data');
    expect($rows)->toHaveCount(1)
        ->and($rows[0]['action'])->toBe('page_viewed')
        ->and($rows[0]['meta'])->toBe(['path' => '/store/requests'])
        ->and($rows[0]['actor']['id'])->toBe($employee->id);
    expect(__('labels.audit_action.page_viewed', [], 'ar'))->toBe('الاطلاع على صفحة');
});
