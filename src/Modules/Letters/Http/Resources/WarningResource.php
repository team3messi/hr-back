<?php

declare(strict_types=1);

namespace Modules\Letters\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Identity\Models\User;
use Modules\Letters\Enums\WarningDecision;
use Modules\Letters\Enums\WarningStatus;
use Modules\Letters\Models\Warning;
use Modules\Letters\Policies\LetterAccess;
use Modules\Letters\Services\LetterAbilities;
use Modules\Shared\Http\Resources\LoadsSummaries;
use Modules\Shared\Support\Summaries;

/**
 * A warning case, in one of three views (G4 #11):
 *  - `full` (HR, the Deputy CEO): everything, incl. HR's proposal, the decision note and the attachment ids;
 *  - `employee` (the employee, even when they are HR / the Deputy CEO staff; from "recorded"): the incident, the
 *    response window, their response and, once informed, the decision, level and number;
 *  - `recommender` (the recommending manager): status + the final level only.
 *
 * @mixin Warning
 */
final class WarningResource extends JsonResource
{
    use LoadsSummaries;

    /** @return list<string> */
    protected static function summaryRelations(): array
    {
        return ['employee', 'recommendedBy', 'dismissedBy.employee'];
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $this->loadSummaries();

        $user = $request->user();
        $access = app(LetterAccess::class);
        $view = match (true) {
            $user instanceof User && $access->warningFull($user, $this->resource) => 'full',
            $user instanceof User && $access->isSubject($user, $this->resource) => 'employee',
            default => 'recommender',
        };

        $informed = $this->informed_at !== null;
        // Outside the full view the decision is revealed only once HR has informed the employee.
        $status = $view !== 'full' && ! $informed && in_array($this->status, [WarningStatus::Proposed, WarningStatus::Approved, WarningStatus::Rejected], true)
            ? 'under_review'
            : $this->status->value;
        $final = $this->decision === WarningDecision::Approved && ($view === 'full' || $informed);

        $head = [
            'id' => $this->id,
            /**
             * F3: what the viewer may do on this case now (same rules as the endpoints).
             *
             * @var array{record: bool, dismiss: bool, respond: bool, propose: bool, decide: bool, inform: bool, signed_copy: bool, view_pdf_link: bool}
             */
            'abilities' => $user instanceof User
                ? app(LetterAbilities::class)->warning($user, $this->resource)
                : array_fill_keys(['record', 'dismiss', 'respond', 'propose', 'decide', 'inform', 'signed_copy', 'view_pdf_link'], false),
        ];
        // Each view returns a literal `view` (the OpenAPI discriminator): full | employee | recommender.
        $base = [
            'employee_id' => $this->employee_id,
            'employee_name' => $this->employee->translatedName(), // in the request language
            /** recommended | recorded | awaiting_proposal | proposed | approved | rejected | informed | dismissed; outside the full view, proposed / approved / rejected show as `under_review` until the employee is informed. */
            'status' => $status,
            /** The approved level (note | warning | final_warning); outside the full view only once informed. */
            'final_level' => $final ? $this->proposed_level?->value : null,
        ];

        if ($view === 'recommender') {
            return [
                ...$head,
                'view' => 'recommender',
                ...$base,
                /** Only on a dismissed recommendation (absent otherwise): the manager learns why. */
                'dismiss_reason' => $this->when($this->status === WarningStatus::Dismissed, fn (): ?string => $this->dismiss_reason),
            ];
        }

        $employeeView = [
            'number' => $view === 'full' || $informed ? $this->number : null,
            'incident_date' => $this->incident_date->toDateString(),
            'description' => $this->description,
            'recorded_at' => $this->recorded_at?->toIso8601String(),
            /** The last day to respond (3 working days after recording). */
            'response_due_on' => $this->response_due_on?->toDateString(),
            'employee_response' => $this->employee_response,
            'responded_at' => $this->responded_at?->toIso8601String(),
            'decision' => $view === 'full' || $informed ? $this->decision?->value : null,
            'informed_at' => $this->informed_at?->toIso8601String(),
        ];

        if ($view === 'employee') {
            return [...$head, 'view' => 'employee', ...$base, ...$employeeView];
        }

        return [
            ...$head,
            'view' => 'full',
            ...$base,
            /** Summary (full view only; display fields). */
            'employee' => Summaries::employee($this->resource->employee, self::viewerOf($request), visible: true),
            ...$employeeView,
            /** manager | hr */
            'source' => $this->source->value,
            'recommended_by_employee_id' => $this->recommended_by_employee_id,
            /** Summary (display fields only; null when you may not open it). */
            'recommended_by' => Summaries::employee($this->resource->recommendedBy, self::viewerOf($request)),
            'proposed_level' => $this->proposed_level?->value,
            'proposal_text' => $this->proposal_text,
            'proposed_at' => $this->proposed_at?->toIso8601String(),
            'decision_note' => $this->decision_note,
            'decided_at' => $this->decided_at?->toIso8601String(),
            'dismissed_by_user_id' => $this->dismissed_by_user_id,
            /** Summary (display fields only; null when you may not open it). */
            'dismissed_by' => Summaries::user($this->resource->dismissedBy, self::viewerOf($request)),
            'dismissed_at' => $this->dismissed_at?->toIso8601String(),
            'dismiss_reason' => $this->dismiss_reason,
            'employee_document_id' => $this->employee_document_id,
            /** @var list<array{id: string, purpose: string|null}> Download via attachments/{id}/download (HR / the Deputy CEO). */
            'attachments' => $this->attachments->sortBy('created_at')->values()->map(fn ($a) => ['id' => $a->id, 'purpose' => $a->getAttribute('purpose')])->all(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
