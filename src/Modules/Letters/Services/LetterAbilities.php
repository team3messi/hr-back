<?php

declare(strict_types=1);

namespace Modules\Letters\Services;

use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Letters\Enums\ThankYouStatus;
use Modules\Letters\Enums\WarningDecision;
use Modules\Letters\Enums\WarningSource;
use Modules\Letters\Enums\WarningStatus;
use Modules\Letters\Models\ThankYouLetter;
use Modules\Letters\Models\Warning;
use Modules\Letters\Policies\LetterAccess;

/**
 * F3 flags of letters: each one answers "would this endpoint succeed for this viewer on this
 * record now" with the rules of WarningRequest / ThankYouLetterRequest and the actions' state checks. Only rules and
 * states the viewer already sees are used (the resource is shown only to viewers who may see the record).
 */
final readonly class LetterAbilities
{
    public function __construct(private LetterAccess $access) {}

    /** @return array{record: bool, dismiss: bool, respond: bool, propose: bool, decide: bool, inform: bool, signed_copy: bool, view_pdf_link: bool} */
    public function warning(User $user, Warning $warning): array
    {
        $subject = $this->access->isSubject($user, $warning);
        $hr = $user->is_active && ! $subject && $user->can(Permission::WarningsManage->value);
        $status = $warning->status;
        $windowOver = $warning->response_due_on !== null && now()->startOfDay()->gt($warning->response_due_on);

        return [
            'record' => $hr && $status === WarningStatus::Recommended,
            'dismiss' => $hr && $status === WarningStatus::Recommended && $warning->source === WarningSource::Manager,
            'respond' => $subject && $user->is_active && $status === WarningStatus::Recorded && $warning->responded_at === null && ! $windowOver,
            'propose' => $hr && ($status === WarningStatus::AwaitingProposal || $status === WarningStatus::Proposed || ($status === WarningStatus::Recorded && $windowOver)),
            'decide' => $status === WarningStatus::Proposed && $this->access->canDecideWarning($user, $warning),
            'inform' => $hr && in_array($status, [WarningStatus::Approved, WarningStatus::Rejected], true),
            'signed_copy' => $hr && $status === WarningStatus::Informed && $warning->decision === WarningDecision::Approved,
            'view_pdf_link' => $warning->body !== null
                && ($this->access->warningFull($user, $warning) || ($this->access->warningAsEmployee($user, $warning) && $warning->informed_at !== null)),
        ];
    }

    /** @return array{update: bool, cancel: bool, approve: bool, acknowledge: bool, signed_copy: bool, view_pdf_link: bool} */
    public function thankYou(User $user, ThankYouLetter $letter): array
    {
        $draft = $letter->status === ThankYouStatus::Draft;
        $issued = $letter->status === ThankYouStatus::Issued;
        $edit = $draft && $this->access->canDraftThankYouFor($user, $letter->employee_id);

        return [
            'update' => $edit,
            'cancel' => $edit,
            'approve' => $draft && $this->access->canApproveThankYou($user, $letter),
            'acknowledge' => $issued && $letter->acknowledged_at === null && $this->access->isRecipient($user, $letter),
            'signed_copy' => $issued && $this->access->thankYouStaff($user) && ! $this->access->isRecipient($user, $letter),
            'view_pdf_link' => $this->access->thankYouFull($user, $letter),
        ];
    }
}
