<?php

declare(strict_types=1);

namespace Modules\Shared\Http\Controllers;

use Modules\Shared\Actions\UpdateSettings;
use Modules\Shared\Http\Requests\ShowSettingsRequest;
use Modules\Shared\Http\Requests\UpdateSettingsRequest;
use Modules\Shared\Http\Resources\SettingsResource;
use Modules\Shared\Services\Settings;

/**
 * @tags Settings
 */
final class SettingsController
{
    /**
     * Show system settings.
     *
     * Every setting. `settings.manage` (system admin, administration) or `attendance.manage` (HR).
     */
    public function show(ShowSettingsRequest $request, Settings $settings): SettingsResource
    {
        return new SettingsResource($settings->all());
    }

    /**
     * Update system settings.
     *
     * Send only the keys to change. `weekend_days` needs `settings.manage`; the attendance settings need
     * `attendance.manage` (HR) or `settings.manage`; a body with a key you may not change → 403.
     * Every change is audit-logged.
     */
    public function update(UpdateSettingsRequest $request, UpdateSettings $updateSettings): SettingsResource
    {
        return new SettingsResource($updateSettings->handle($request->changes()));
    }
}
