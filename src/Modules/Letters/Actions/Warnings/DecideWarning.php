<?php

declare(strict_types=1);

namespace Modules\Letters\Actions\Warnings;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Models\User;
use Modules\Letters\Contracts\LetterRenderer;
use Modules\Letters\Enums\WarningDecision;
use Modules\Letters\Enums\WarningLevel;
use Modules\Letters\Enums\WarningStatus;
use Modules\Letters\Events\WarningDecided;
use Modules\Letters\Models\Warning;
use Modules\Letters\Policies\LetterAccess;
use Modules\Letters\Services\EmployeeLetterValues;
use Modules\Shared\Services\DocumentNumber;

/**
 * G4 / V3: the Deputy CEO (the CEO for a case about the Deputy CEO; never the subject, never HR) approves or rejects
 * HR's proposal; the decision is audited (Warning is Auditable: actor, case, decision; the texts are excluded). Approval numbers the warning (WR-YYYY-NNNN) and freezes the
 * letter text from the active template of the level; HR is notified to inform the employee.
 */
final readonly class DecideWarning
{
    public function __construct(
        private DocumentNumber $numbers,
        private LetterRenderer $renderer,
        private EmployeeLetterValues $values,
        private LetterAccess $access,
    ) {}

    public function handle(Warning $warning, User $administration, WarningDecision $decision, ?string $note): Warning
    {
        return DB::transaction(function () use ($warning, $administration, $decision, $note): Warning {
            $warning = Warning::query()->with('employee')->lockForUpdate()->findOrFail($warning->id);

            if ($warning->status !== WarningStatus::Proposed) {
                throw ValidationException::withMessages(['warning' => __('letters.wrong_status')]);
            }

            if (! $this->access->canDecideWarning($administration, $warning)) {
                throw new AuthorizationException(__('letters.cannot_decide'));
            }

            $changes = [
                'status' => $decision === WarningDecision::Approved ? WarningStatus::Approved : WarningStatus::Rejected,
                'decision' => $decision,
                'decision_note' => $note,
                'decided_by_user_id' => $administration->id,
                'decided_at' => now(),
            ];

            if ($decision === WarningDecision::Approved) {
                $level = $warning->proposed_level ?? WarningLevel::Warning;
                $letter = $this->renderer->render($level->letterKind(), [
                    ...$this->values->for($warning->employee),
                    'incident_date' => $warning->incident_date->toDateString(),
                    'incident_description' => $warning->description,
                    'decision_note' => $note,
                ]);

                $changes['number'] = $this->numbers->next('warning', 'WR');
                $changes['body'] = $letter->bodyHtml;
            }

            $warning->update($changes);
            WarningDecided::dispatch($warning->id);

            return $warning;
        });
    }
}
