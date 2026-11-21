<?php

declare(strict_types=1);

namespace Modules\Complaints\Services;

use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Shared\Services\Settings;

/** The complaint settings: the Administration & HR director (CP2) and the overdue period. */
final readonly class ComplaintSettings
{
    public const int DEFAULT_OVERDUE_WORKING_DAYS = 10;

    public function __construct(private Settings $settings) {}

    public const string DIRECTOR_KEY = 'complaints_escalation_user_id';

    /**
     * The designated Administration & HR director, when set, active, still holding hr and linked to an employee
     * record (G-02 / H-14): a stale setting never puts anyone in the HR pool.
     */
    public function director(): ?User
    {
        $id = $this->settings->get(self::DIRECTOR_KEY);
        $user = is_string($id) ? User::query()->where('is_active', true)->whereNotNull('employee_id')->find($id) : null;

        return $user instanceof User && $user->hasRole(Role::Hr->value) ? $user : null;
    }

    /** G-02 / H-14: the director setting is cleared when its holder loses hr. */
    public function clearDirectorIf(string $userId): void
    {
        if ($this->settings->get(self::DIRECTOR_KEY) === $userId) {
            $this->settings->set(self::DIRECTOR_KEY, null);
        }
    }

    public function overdueWorkingDays(): int
    {
        $days = $this->settings->get('complaints_overdue_working_days');

        return is_int($days) && $days > 0 ? $days : self::DEFAULT_OVERDUE_WORKING_DAYS;
    }
}
