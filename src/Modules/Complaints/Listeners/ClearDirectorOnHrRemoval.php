<?php

declare(strict_types=1);

namespace Modules\Complaints\Listeners;

use Modules\Complaints\Services\ComplaintSettings;
use Modules\Identity\Enums\Role;
use Modules\Identity\Events\ProtectedRolesChanged;

/** G-02 / H-14: the HR director setting is cleared as soon as its holder loses the hr role. */
final readonly class ClearDirectorOnHrRemoval
{
    public function __construct(private ComplaintSettings $settings) {}

    public function handle(ProtectedRolesChanged $event): void
    {
        if (in_array(Role::Hr->value, $event->removed, true)) {
            $this->settings->clearDirectorIf($event->userId);
        }
    }
}
