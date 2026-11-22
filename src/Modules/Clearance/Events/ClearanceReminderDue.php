<?php

declare(strict_types=1);

namespace Modules\Clearance\Events;

/** An incomplete clearance is due for its periodic reminder (clearance_reminder_working_days). */
final readonly class ClearanceReminderDue
{
    public function __construct(public string $clearanceId) {}
}
