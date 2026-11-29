<?php

declare(strict_types=1);

namespace Modules\Shared\Services;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Events\SettingChanged;
use Modules\Shared\Models\Setting;

/**
 * Typed access to system settings. Defaults come from config('hr.settings');
 * stored values override them. Every change is audit-logged.
 */
final class Settings
{
    private const string CACHE_KEY = 'hr.settings';

    public function __construct(private readonly AuditLogger $audit) {}

    public function get(string $key): mixed
    {
        $this->assertKnown($key);

        return $this->all()[$key];
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        /** @var array<string, mixed> $stored */
        $stored = Cache::rememberForever(self::CACHE_KEY, fn (): array => Setting::query()->pluck('value', 'key')->all());

        return array_merge($this->defaults(), array_intersect_key($stored, $this->defaults()));
    }

    public function set(string $key, mixed $value): void
    {
        $this->assertKnown($key);

        $old = $this->get($key);

        if ($old === $value) {
            return;
        }

        $actorId = Auth::id();

        if ($value === null) {
            // null = "not set" (e.g. no complaint escalation director): drop the stored row (the jsonb column is NOT NULL).
            Setting::query()->where('key', $key)->delete();
        } else {
            Setting::query()->updateOrCreate(
                ['key' => $key],
                ['value' => $value, 'updated_by_user_id' => is_string($actorId) ? $actorId : null],
            );
        }

        Cache::forget(self::CACHE_KEY);

        // The logo is a large data URI: the audit log only says that it was set or removed.
        $shown = fn (mixed $v): mixed => $key === 'print_logo' && $v !== null ? '[image]' : $v;

        $this->audit->record(
            AuditAction::SettingChanged,
            old: [$key => $shown($old)],
            new: [$key => $shown($value)],
            meta: ['key' => $key],
        );

        // After commit (or right away outside a transaction), and after the cache was cleared above.
        DB::afterCommit(fn () => SettingChanged::dispatch($key, $old, $value));
    }

    /** @return list<int> Carbon day numbers (0 = Sunday ... 6 = Saturday). */
    public function weekendDays(): array
    {
        /** @var list<int> $days */
        $days = $this->get('weekend_days');

        return $days;
    }

    /** @return array<string, mixed> */
    private function defaults(): array
    {
        /** @var array<string, mixed> $defaults */
        $defaults = config('hr.settings');

        return $defaults;
    }

    private function assertKnown(string $key): void
    {
        if (! array_key_exists($key, $this->defaults())) {
            throw new InvalidArgumentException(sprintf('Unknown setting "%s".', $key));
        }
    }
}
