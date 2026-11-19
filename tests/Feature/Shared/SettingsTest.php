<?php

declare(strict_types=1);

use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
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
