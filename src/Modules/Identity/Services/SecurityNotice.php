<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

use Modules\Identity\Enums\PasswordResetRequestStatus;
use Modules\Identity\Models\PasswordResetRequest;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;

/**
 * H-01 (owner): after a password reset approved for an account WITHOUT an email, its holder sees, until they change
 * a password of their own: who asked for it, who approved it and the account's recent logins (to spot a login that wasn't theirs).
 */
final class SecurityNotice
{
    public const int RECENT_LOGINS = 10;

    /**
     * @return array{reset_requested_by: array{id: string, name: string}, reset_approved_by: array{id: string, name: string}|null, reset_at: string|null, recent_logins: list<array{at: string, ip_address: string|null}>}|null
     */
    public static function for(User $user): ?array
    {
        $reset = PasswordResetRequest::query()->with('requestedBy')
            ->where('user_id', $user->id)->where('status', PasswordResetRequestStatus::Approved)
            ->latest('decided_at')->first();

        // V36: shown until the holder sets a password of their own after the approved reset (no longer read from
        // must_change_password, which is always false).
        if (! $reset instanceof PasswordResetRequest || $user->hasSetOwnPassword($reset->decided_at)) {
            return null;
        }

        $approver = $reset->decided_by_user_id === null ? null : User::query()->find($reset->decided_by_user_id);

        $logins = [];
        $rows = AuditLog::query()->where('action', AuditAction::LoginSucceeded)
            ->where('subject_id', $user->id)->latest('occurred_at')->latest('id')->limit(self::RECENT_LOGINS)->get();
        foreach ($rows as $log) {
            $logins[] = ['at' => $log->occurred_at->toIso8601String(), 'ip_address' => $log->ip_address];
        }

        return [
            'reset_requested_by' => ['id' => $reset->requestedBy->id, 'name' => $reset->requestedBy->name],
            'reset_approved_by' => $approver instanceof User ? ['id' => $approver->id, 'name' => $approver->name] : null,
            'reset_at' => $reset->decided_at?->toIso8601String(),
            'recent_logins' => $logins,
        ];
    }
}
