<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Events\SettingChanged;
use Modules\Shared\Models\AuditLog;
use Modules\Shared\Services\Settings;

it('defaults the weekend to Friday only', function () {
    expect(app(Settings::class)->weekendDays())->toBe([5]);
});

it('stores a changed setting, overriding the default', function () {
    app(Settings::class)->set('weekend_days', [5, 6]);

    expect(app(Settings::class)->weekendDays())->toBe([5, 6])
        ->and(app(Settings::class)->all()['weekend_days'])->toBe([5, 6]);
});

it('audit-logs every settings change with old and new values and the actor', function () {
    $actor = User::factory()->create();
    $this->actingAs($actor);

    app(Settings::class)->set('weekend_days', [5, 6]);

    $entry = AuditLog::query()->where('action', AuditAction::SettingChanged)->sole();

    expect($entry->old_values)->toBe(['weekend_days' => [5]])
        ->and($entry->new_values)->toBe(['weekend_days' => [5, 6]])
        ->and($entry->actor_user_id)->toBe($actor->id);
});

it('does not log or write when the value is unchanged', function () {
    app(Settings::class)->set('weekend_days', [5]);

    expect(AuditLog::query()->where('action', AuditAction::SettingChanged)->count())->toBe(0);
});

it('rejects unknown settings', function () {
    app(Settings::class)->set('not_a_setting', true);
})->throws(InvalidArgumentException::class);

it('dispatches SettingChanged after commit with the new value already readable', function () {
    $seen = null;
    Event::listen(
        SettingChanged::class,
        function (SettingChanged $e) use (&$seen) {
            $seen = [$e->key, $e->old, $e->new, app(Settings::class)->weekendDays()];
        },
    );

    // Outside a transaction: fires right away, AFTER the cache was cleared.
    app(Settings::class)->set('weekend_days', [5, 6]);

    expect($seen)->toBe(['weekend_days', [5], [5, 6], [5, 6]]);
});

it('does not dispatch SettingChanged when the transaction rolls back', function () {
    $fired = false;
    Event::listen(SettingChanged::class, function () use (&$fired) {
        $fired = true;
    });

    try {
        DB::transaction(function () {
            app(Settings::class)->set('weekend_days', [5, 6]);
            throw new RuntimeException('rollback');
        });
    } catch (RuntimeException) {
    }

    expect($fired)->toBeFalse();
});
