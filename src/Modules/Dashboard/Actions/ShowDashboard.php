<?php

declare(strict_types=1);

namespace Modules\Dashboard\Actions;

use Illuminate\Support\Facades\Cache;
use Modules\Dashboard\Services\DashboardViewer;
use Modules\Dashboard\Services\DashboardWidgets;
use Modules\Identity\Models\User;

/**
 * Q-D1: computed on request, cached up to 60 s PER USER (never per role). The key carries the viewer's fingerprint
 * (roles, permissions, department, headed subtree), so any change of those rights is served fresh at once.
 */
final readonly class ShowDashboard
{
    public const int TTL_SECONDS = 60;

    public function __construct(private DashboardWidgets $widgets) {}

    /** @return list<array{key: string, kind: string, value: mixed, link?: string, as_of: string}> */
    public function handle(User $user, string $locale): array
    {
        $viewer = DashboardViewer::of($user);
        $key = "dashboard:{$user->id}:{$locale}:{$viewer->fingerprint()}";

        return Cache::remember($key, self::TTL_SECONDS, fn (): array => $this->widgets->for($viewer, $locale));
    }
}
