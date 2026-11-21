<?php

declare(strict_types=1);

namespace Modules\Letters\Actions\Warnings;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Models\User;
use Modules\Letters\Enums\WarningSource;
use Modules\Letters\Enums\WarningStatus;
use Modules\Letters\Events\WarningDismissed;
use Modules\Letters\Models\Warning;

/**
 * Owner decision: HR may dismiss a MANAGER's recommendation while it is still only recommended (never recorded, so
 * the employee was never told and never sees it). Not for HR-started cases; nobody dismisses a case about themselves.
 * The recommending manager is notified with the reason.
 */
final class DismissWarningRecommendation
{
    public function handle(Warning $warning, User $hr, string $reason): Warning
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => __('validation.required', ['attribute' => 'reason'])]);
        }

        return DB::transaction(function () use ($warning, $hr, $reason): Warning {
            $warning = Warning::query()->lockForUpdate()->findOrFail($warning->id);

            if ($warning->status !== WarningStatus::Recommended || $warning->source !== WarningSource::Manager) {
                throw ValidationException::withMessages(['warning' => __('letters.wrong_status')]);
            }

            if ($hr->employee_id !== null && $hr->employee_id === $warning->employee_id) {
                throw ValidationException::withMessages(['warning' => __('letters.warning_self')]);
            }

            $warning->update([
                'status' => WarningStatus::Dismissed,
                'dismissed_by_user_id' => $hr->id,
                'dismissed_at' => now(),
                'dismiss_reason' => $reason,
            ]);

            WarningDismissed::dispatch($warning->id);

            return $warning;
        });
    }
}
