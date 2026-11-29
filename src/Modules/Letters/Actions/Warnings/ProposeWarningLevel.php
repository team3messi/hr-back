<?php

declare(strict_types=1);

namespace Modules\Letters\Actions\Warnings;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Models\User;
use Modules\Letters\Enums\WarningLevel;
use Modules\Letters\Enums\WarningStatus;
use Modules\Letters\Models\Warning;

/**
 * G4 #8, changed by the owner (2026-11-28): HR chooses one of the three levels (no forced progression) once the employee
 * responded or the window ended, and the warning is issued at once, with no approval step; HR then informs the employee.
 * A case still waiting in `proposed` from before may be issued the same way.
 */
final readonly class ProposeWarningLevel
{
    public function __construct(private DecideWarning $decide) {}

    public function handle(Warning $warning, User $hr, WarningLevel $level, string $text): Warning
    {
        return DB::transaction(function () use ($warning, $hr, $level, $text): Warning {
            $warning = Warning::query()->lockForUpdate()->findOrFail($warning->id);
            $windowOver = $warning->status === WarningStatus::Recorded
                && $warning->response_due_on !== null && now()->startOfDay()->gt($warning->response_due_on);

            if (! in_array($warning->status, [WarningStatus::AwaitingProposal, WarningStatus::Proposed], true) && ! $windowOver) {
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

            return $this->decide->issue($warning, $hr);
        });
    }
}
