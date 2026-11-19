<?php

declare(strict_types=1);

namespace Modules\Complaints\Services;

use Modules\Identity\Models\User;
use Modules\Shared\Services\Settings;

/** The complaint settings: the Administration & HR director (CP2) and the overdue period. */
final readonly class ComplaintSettings
{
    public const int DEFAULT_OVERDUE_WORKING_DAYS = 10;

    public function __construct(private Settings $settings) {}

    /** The designated Administration & HR director, when set and active. */
    public function director(): ?User
    {
        $id = $this->settings->get('complaints_escalation_user_id');

        return is_string($id) ? User::query()->where('is_active', true)->find($id) : null;
    }

    public function overdueWorkingDays(): int
    {
        $days = $this->settings->get('complaints_overdue_working_days');

        return is_int($days) && $days > 0 ? $days : self::DEFAULT_OVERDUE_WORKING_DAYS;
    }
}
