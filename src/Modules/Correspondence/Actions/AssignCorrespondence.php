<?php

declare(strict_types=1);

namespace Modules\Correspondence\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Correspondence\Enums\CorrespondenceStatus;
use Modules\Correspondence\Models\Correspondence;
use Modules\Correspondence\Models\CorrespondenceAssignee;
use Modules\Correspondence\Services\CorrespondenceAccess;
use Modules\Correspondence\Services\CorrespondenceAudit;
use Modules\Correspondence\Services\CorrespondenceNotifier;
use Modules\Correspondence\Services\LetterStatus;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;

/**
 * CO1 / CO3: HR assigns active accounts with an employee record (never a person a confidential letter concerns: one
 * generic 422 that never says why). The first assignment makes a registered letter `assigned`. A closed letter is
 * read-only. The new assignees are notified (generic text for a confidential letter). Audited.
 */
final readonly class AssignCorrespondence
{
    public function __construct(
        private CorrespondenceAccess $access,
        private LetterStatus $status,
        private CorrespondenceAudit $audit,
        private CorrespondenceNotifier $notifier,
    ) {}

    /** @param  list<string>  $userIds */
    public function handle(User $actor, Correspondence $letter, array $userIds): Correspondence
    {
        [$locked, $added] = DB::transaction(function () use ($actor, $letter, $userIds): array {
            $locked = Correspondence::query()->whereKey($letter->id)->lockForUpdate()->firstOrFail();

            if ($locked->isClosed()) {
                throw ValidationException::withMessages(['correspondence' => __('correspondence.closed_read_only')]);
            }

            $users = User::query()->whereKey($userIds)->get();
            $eligible = $users->filter(fn (User $u): bool => $u->is_active && $u->employee_id !== null && ! $this->access->concerns($locked, $u->employee_id));

            if ($eligible->count() !== count($userIds)) {
                throw ValidationException::withMessages(['user_ids' => __('correspondence.assignee_not_allowed')]);
            }

            $active = CorrespondenceAssignee::query()->where('correspondence_id', $locked->id)->whereNull('removed_at')->pluck('user_id')->all();
            $added = $eligible->reject(fn (User $u): bool => in_array($u->id, $active, true))->values();

            foreach ($added as $user) {
                CorrespondenceAssignee::query()->create([
                    'correspondence_id' => $locked->id, 'user_id' => $user->id, 'assigned_by_user_id' => $actor->id, 'assigned_at' => now(),
                ]);
            }

            if ($added->isNotEmpty()) {
                if ($locked->status === CorrespondenceStatus::Registered) {
                    $this->status->move($locked, CorrespondenceStatus::Assigned, $actor);
                }

                $this->audit->record(AuditAction::CorrespondenceAssigned, $locked, meta: ['user_ids' => $added->modelKeys()]);
            }

            return [$locked, $added];
        });

        if ($added->isNotEmpty()) {
            DB::afterCommit(fn () => $this->notifier->assigned($locked, $added));
        }

        return $locked;
    }
}
