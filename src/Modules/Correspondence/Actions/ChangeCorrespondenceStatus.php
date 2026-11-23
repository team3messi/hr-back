<?php

declare(strict_types=1);

namespace Modules\Correspondence\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Correspondence\Enums\CorrespondenceStatus;
use Modules\Correspondence\Models\Correspondence;
use Modules\Correspondence\Services\CorrespondenceAccess;
use Modules\Correspondence\Services\CorrespondenceAudit;
use Modules\Correspondence\Services\LetterStatus;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * CO3: HR and the active assignees set `in_progress` or `closed`; `in_progress` on a closed letter is a REOPEN, HR's
 * only (audited as such). The same status again → 422. The rights are re-checked under the lock.
 */
final readonly class ChangeCorrespondenceStatus
{
    public function __construct(private CorrespondenceAccess $access, private LetterStatus $status, private CorrespondenceAudit $audit) {}

    public function handle(User $user, Correspondence $letter, CorrespondenceStatus $to): Correspondence
    {
        return DB::transaction(function () use ($user, $letter, $to): Correspondence {
            $locked = Correspondence::query()->whereKey($letter->id)->lockForUpdate()->firstOrFail();
            $reopen = $locked->isClosed();

            if (! ($reopen ? $this->access->mayManage($user, $locked) : $this->access->mayWork($user, $locked))) {
                throw new AccessDeniedHttpException;
            }

            if ($locked->status === $to || ! in_array($to, [CorrespondenceStatus::InProgress, CorrespondenceStatus::Closed], true)) {
                throw ValidationException::withMessages(['status' => __('correspondence.status_invalid')]);
            }

            $from = $locked->status;
            $this->status->move($locked, $to, $user);

            $this->audit->record(
                $reopen ? AuditAction::CorrespondenceReopened : AuditAction::CorrespondenceStatusChanged,
                $locked,
                ['status' => $from->value],
                ['status' => $to->value],
            );

            return $locked;
        });
    }
}
