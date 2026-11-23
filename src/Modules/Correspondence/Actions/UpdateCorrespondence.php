<?php

declare(strict_types=1);

namespace Modules\Correspondence\Actions;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Correspondence\Models\Correspondence;
use Modules\Correspondence\Models\CorrespondenceAssignee;
use Modules\Correspondence\Models\CorrespondenceConcern;
use Modules\Correspondence\Services\CorrespondenceAudit;
use Modules\Correspondence\Services\ReplyReference;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;

/**
 * CO1: HR edits the sent fields of an open letter (a closed one is read-only until reopened). `concerns` is the full
 * list and may only grow (rows are never deleted). C4: a confidential letter never keeps an assignee it concerns (one generic 422). Audited (content masked when
 * the letter is or was confidential).
 */
final readonly class UpdateCorrespondence
{
    private const array FIELDS = ['letter_date', 'counterparty', 'subject', 'summary', 'is_confidential', 'due_on', 'external_reference'];

    public function __construct(private ReplyReference $replies, private CorrespondenceAudit $audit) {}

    /** @param  array<string, mixed>  $data validated */
    public function handle(User $user, Correspondence $letter, array $data): Correspondence
    {
        return DB::transaction(function () use ($user, $letter, $data): Correspondence {
            $locked = Correspondence::query()->whereKey($letter->id)->lockForUpdate()->firstOrFail();

            if ($locked->isClosed()) {
                throw ValidationException::withMessages(['correspondence' => __('correspondence.closed_read_only')]);
            }

            $wasConfidential = $locked->is_confidential;
            $locked->fill(Arr::only($data, self::FIELDS));

            if (array_key_exists('in_reply_to_id', $data)) {
                $locked->in_reply_to_id = $this->replies->resolve($user, $locked->direction, $data['in_reply_to_id'], $locked->id);
            }

            $old = Arr::only($locked->getOriginal(), array_keys($locked->getDirty()));
            $new = $locked->getDirty();
            $locked->save();

            if (array_key_exists('concerns', $data)) {
                $concerns = RegisterCorrespondence::ids($data['concerns']);
                $before = CorrespondenceConcern::query()->where('correspondence_id', $locked->id)->pluck('employee_id')->sort()->values()->all();

                // The rows are never deleted (database trigger): the list only grows (one generic 422 otherwise).
                if (array_diff($before, $concerns) !== []) {
                    throw ValidationException::withMessages(['concerns' => __('correspondence.concerns_only_grow')]);
                }

                foreach (array_diff($concerns, $before) as $employeeId) {
                    CorrespondenceConcern::query()->create(['correspondence_id' => $locked->id, 'employee_id' => $employeeId]);
                }

                if (array_diff($concerns, $before) !== []) {
                    $old['concerns'] = $before;
                    $new['concerns'] = $concerns;
                }
            }

            if ($locked->is_confidential && $this->concernsAnAssignee($locked)) {
                throw ValidationException::withMessages(['concerns' => __('correspondence.assignee_not_allowed')]);
            }

            if ($new !== []) {
                $this->audit->record(AuditAction::Updated, $locked, $old, $new, confidential: $wasConfidential);
            }

            return $locked;
        });
    }

    private function concernsAnAssignee(Correspondence $letter): bool
    {
        return CorrespondenceAssignee::query()->where('correspondence_assignees.correspondence_id', $letter->id)->whereNull('removed_at')
            ->join('users', 'users.id', '=', 'correspondence_assignees.user_id')
            ->join('correspondence_concerns', fn ($j) => $j->on('correspondence_concerns.employee_id', '=', 'users.employee_id')
                ->where('correspondence_concerns.correspondence_id', '=', $letter->id))
            ->exists();
    }
}
