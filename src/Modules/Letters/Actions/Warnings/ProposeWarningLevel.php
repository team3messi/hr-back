<?php

declare(strict_types=1);

namespace Modules\Letters\Actions\Warnings;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Models\User;
use Modules\Letters\Enums\WarningLevel;
use Modules\Letters\Enums\WarningStatus;
use Modules\Letters\Events\WarningProposed;
use Modules\Letters\Models\Warning;

/**
 * G4 #8: HR proposes one of the three levels (no forced progression) once the employee responded or the window ended;
 * The Deputy CEO (warnings.decide) is notified to decide.
 */
final class ProposeWarningLevel
{
    public function handle(Warning $warning, User $hr, WarningLevel $level, string $text): Warning
    {
        return DB::transaction(function () use ($warning, $hr, $level, $text): Warning {
            $warning = Warning::query()->lockForUpdate()->findOrFail($warning->id);
            $windowOver = $warning->status === WarningStatus::Recorded
                && $warning->response_due_on !== null && now()->startOfDay()->gt($warning->response_due_on);

            if ($warning->status !== WarningStatus::AwaitingProposal && ! $windowOver) {
                throw ValidationException::withMessages(['warning' => __('letters.wrong_status')]);
            }

            if ($hr->employee_id !== null && $hr->employee_id === $warning->employee_id) {
                throw ValidationException::withMessages(['warning' => __('letters.warning_self')]);
            }

            $warning->update([
                'status' => WarningStatus::Proposed,
                'proposed_level' => $level,
                'proposal_text' => $text,
                'proposed_by_user_id' => $hr->id,
                'proposed_at' => now(),
            ]);

            WarningProposed::dispatch($warning->id);

            return $warning;
        });
    }
}
