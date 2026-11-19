<?php

declare(strict_types=1);

namespace Modules\Letters\Actions\Warnings;

use Illuminate\Support\Facades\DB;
use Modules\Letters\Enums\WarningStatus;
use Modules\Letters\Events\WarningAwaitingProposal;
use Modules\Letters\Models\Warning;

/**
 * Daily (warnings:response-deadlines): recorded cases whose response window ended without a response move to
 * awaiting_proposal and HR is notified. Idempotent; one row lock per case (SKIP LOCKED).
 */
final class CloseWarningResponseWindows
{
    public function handle(): int
    {
        $closed = 0;
        $ids = Warning::query()
            ->where('status', WarningStatus::Recorded)
            ->whereDate('response_due_on', '<', now()->toDateString())
            ->pluck('id');

        foreach ($ids as $id) {
            $closed += DB::transaction(function () use ($id): int {
                $warning = Warning::query()->whereKey($id)->where('status', WarningStatus::Recorded)->lock('for update skip locked')->first();

                if (! $warning instanceof Warning) {
                    return 0;
                }

                $warning->update(['status' => WarningStatus::AwaitingProposal]);
                WarningAwaitingProposal::dispatch($warning->id);

                return 1;
            });
        }

        return $closed;
    }
}
