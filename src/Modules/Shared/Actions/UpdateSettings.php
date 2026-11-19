<?php

declare(strict_types=1);

namespace Modules\Shared\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Shared\Services\Settings;

/** Applies validated setting changes through the Settings service (each change is audit-logged there). */
final readonly class UpdateSettings
{
    public function __construct(private Settings $settings) {}

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed> all settings after the change
     */
    public function handle(array $changes): array
    {
        DB::transaction(function () use ($changes): void {
            foreach ($changes as $key => $value) {
                $this->settings->set($key, $value);
            }
        });

        return $this->settings->all();
    }
}
