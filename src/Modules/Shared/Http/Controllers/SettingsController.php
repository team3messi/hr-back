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
     * `settings.manage` only (system admin, administration).
     */
    public function show(ShowSettingsRequest $request, Settings $settings): SettingsResource
    {
        return new SettingsResource($settings->all());
    }

    /**
     * Update system settings.
     *
     * `settings.manage` only. Send only the keys to change. Every change is audit-logged.
     */
    public function update(UpdateSettingsRequest $request, UpdateSettings $updateSettings): SettingsResource
    {
        return new SettingsResource($updateSettings->handle($request->changes()));
    }
}
