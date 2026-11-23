<?php

declare(strict_types=1);

namespace Modules\Correspondence\Actions;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Modules\Correspondence\Enums\CorrespondenceDirection;
use Modules\Correspondence\Enums\CorrespondenceStatus;
use Modules\Correspondence\Models\Correspondence;
use Modules\Correspondence\Models\CorrespondenceConcern;
use Modules\Correspondence\Models\CorrespondenceStatusEvent;
use Modules\Correspondence\Services\CorrespondenceAudit;
use Modules\Correspondence\Services\ReplyReference;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\DocumentNumber;
use Modules\Shared\Services\OwnRecordGuard;

/**
 * CO1 / Q-CO1: HR registers a letter. The number (IN-YYYY-NNNN / OUT-YYYY-NNNN, the registration year) comes from
 * DocumentNumber inside the transaction, so a refused registration takes no number and numbers stay gapless.
 * Audited (a confidential letter's content is masked).
 */
final readonly class RegisterCorrespondence
{
    public function __construct(private DocumentNumber $numbers, private ReplyReference $replies, private CorrespondenceAudit $audit) {}

    /** @param  array<string, mixed>  $data validated */
    public function handle(User $user, array $data): Correspondence
    {
        return DB::transaction(function () use ($user, $data): Correspondence {
            $direction = CorrespondenceDirection::from(is_string($data['direction']) ? $data['direction'] : '');
            $replyTo = $this->replies->resolve($user, $direction, $data['in_reply_to_id'] ?? null);

            $letter = Correspondence::query()->create([
                ...Arr::only($data, ['letter_date', 'counterparty', 'subject', 'summary', 'is_confidential', 'due_on', 'external_reference']),
                'direction' => $direction,
                'number' => $this->numbers->next('correspondence_'.$direction->value, $direction->prefix()),
                'year' => (int) now()->format('Y'),
                'registered_on' => now()->toDateString(),
                'status' => CorrespondenceStatus::Registered,
                'in_reply_to_id' => $replyTo,
                'created_by_user_id' => $user->id,
            ]);

            $concerns = self::ids($data['concerns'] ?? []);

            foreach ($concerns as $employeeId) {
                CorrespondenceConcern::query()->create(['correspondence_id' => $letter->id, 'employee_id' => $employeeId]);
            }

            CorrespondenceStatusEvent::query()->create([
                'correspondence_id' => $letter->id, 'from_status' => null, 'to_status' => CorrespondenceStatus::Registered->value,
                'actor_user_id' => $user->id, 'occurred_at' => now(),
            ]);

            $this->audit->record(AuditAction::CorrespondenceRegistered, $letter, new: [
                ...Arr::only($letter->attributesToArray(), ['number', 'direction', 'letter_date', 'registered_on', 'counterparty', 'subject', 'summary', 'is_confidential', 'due_on', 'external_reference', 'in_reply_to_id']),
                'concerns' => $concerns,
            ]);

            return $letter;
        });
    }

    /** @return list<string> canonical, distinct */
    public static function ids(mixed $values): array
    {
        return array_values(array_unique(array_map(fn (mixed $id): string => OwnRecordGuard::canonical(is_string($id) ? $id : ''), is_array($values) ? $values : [])));
    }
}
