<?php

declare(strict_types=1);

namespace Modules\Identity\Actions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Enums\PasswordResetRequestKind;
use Modules\Identity\Enums\PasswordResetRequestStatus;
use Modules\Identity\Events\PasswordResetDecided;
use Modules\Identity\Events\TemporaryPasswordIssued;
use Modules\Identity\Models\PasswordResetRequest;
use Modules\Identity\Models\User;
use Modules\Identity\Services\AuthTokens;
use Modules\Identity\Services\EmailChange;
use Modules\Identity\Services\PasswordResetApproval;
use Modules\Identity\Services\RoleGrantGuard;
use Modules\Identity\Services\TemporaryPasswordGenerator;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;

/**
 * G-44: approving a FIRST email starts the G-41 confirmation of the new address (no password).
 * H-01 option B: approve (a one-time password, returned ONCE to the approver; change forced at first login; every
 * session revoked; the holder told in-app; the other seat told) or reject a reset for an account without an email.
 * The request row is locked, so a double decision can't run twice.
 */
final readonly class DecidePasswordResetRequest
{
    public function __construct(
        private TemporaryPasswordGenerator $passwords,
        private AuthTokens $tokens,
        private AuditLogger $audit,
        private EmailChange $emailChange,
    ) {}

    /** @return array{request: PasswordResetRequest, temporary_password: string|null} */
    public function handle(PasswordResetRequest $request, User $decider, bool $approve, ?string $note): array
    {
        return DB::transaction(function () use ($request, $decider, $approve, $note): array {
            $locked = PasswordResetRequest::query()->with('user')->lockForUpdate()->findOrFail($request->id);

            if ($locked->status !== PasswordResetRequestStatus::Pending) {
                throw ValidationException::withMessages(['request' => __('identity.reset_request_not_pending')]);
            }

            if (! PasswordResetApproval::mayDecide($decider, $locked)) {
                throw new AuthorizationException;
            }

            $password = null;

            // G-41 / H-29 (re-verification), re-checked at approval: an account that became sensitive meanwhile never
            // takes the approval path, whatever the kind (no readable password, no API email change).
            if ($approve && RoleGrantGuard::protectedChanges([], array_values(array_filter($locked->user->getRoleNames()->all(), is_string(...))))['added'] !== []) {
                throw ValidationException::withMessages(['request' => __('identity.sensitive_needs_email')]);
            }

            if ($approve && $locked->kind === PasswordResetRequestKind::FirstEmail) {
                // G-44: approval only opens the G-41 flow: the confirmation goes to the new address, which goes live
                // once confirmed. No password is issued.
                $this->emailChange->request($locked->user, (string) $locked->email, 'approved_first_email');
            } elseif ($approve) {
                $account = User::query()->whereKey($locked->user_id)->lockForUpdate()->firstOrFail();
                $password = $this->passwords->generate();
                $account->forceFill(['password' => $password, 'must_change_password' => false])->save(); // V36
                $this->tokens->revokeAll($account);
                $this->audit->record(AuditAction::TemporaryPasswordIssued, $account, meta: ['reason' => 'approved_reset_request', 'request_id' => $locked->id]);
                TemporaryPasswordIssued::dispatch($account->id, $decider->id);
            }

            $locked->update([
                'status' => $approve ? PasswordResetRequestStatus::Approved : PasswordResetRequestStatus::Rejected,
                'decided_by_user_id' => $decider->id,
                'decided_at' => now(),
                'decision_note' => $note,
            ]);

            PasswordResetDecided::dispatch($locked->id);

            return ['request' => $locked, 'temporary_password' => $password];
        });
    }
}
