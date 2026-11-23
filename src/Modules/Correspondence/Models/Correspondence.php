<?php

declare(strict_types=1);

namespace Modules\Correspondence\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Modules\Correspondence\Enums\CorrespondenceDirection;
use Modules\Correspondence\Enums\CorrespondenceStatus;
use Modules\Identity\Models\User;

/**
 * An incoming or outgoing letter (الصادر والوارد, PHASE_11_PLAN §0.5 CO1–CO7, §8). Never deleted (database triggers).
 * Audited explicitly (CorrespondenceAudit): a confidential letter's content never reaches the audit log.
 *
 * @property string $id
 * @property CorrespondenceDirection $direction
 * @property string $number
 * @property int $year
 * @property string|null $external_reference
 * @property Carbon $letter_date
 * @property Carbon $registered_on
 * @property string $counterparty
 * @property string $subject
 * @property string|null $summary
 * @property bool $is_confidential
 * @property CorrespondenceStatus $status
 * @property Carbon|null $due_on
 * @property string|null $in_reply_to_id
 * @property Carbon|null $closed_at
 * @property Carbon|null $last_due_reminder_at
 * @property Carbon|null $last_overdue_notice_at
 * @property string $created_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $createdBy
 * @property-read Correspondence|null $inReplyTo
 * @property-read Collection<int, Correspondence> $replies
 * @property-read Collection<int, CorrespondenceAssignee> $activeAssignees
 * @property-read Collection<int, CorrespondenceConcern> $concerns
 * @property-read Collection<int, CorrespondenceComment> $comments
 * @property-read Collection<int, CorrespondenceAttachment> $attachments
 */
#[Fillable(['direction', 'number', 'year', 'external_reference', 'letter_date', 'registered_on', 'counterparty', 'subject', 'summary',
    'is_confidential', 'status', 'due_on', 'in_reply_to_id', 'closed_at', 'last_due_reminder_at', 'last_overdue_notice_at', 'created_by_user_id'])]
final class Correspondence extends Model
{
    use HasUuids;

    /** The content fields: never written to the audit log for a confidential letter. */
    public const array CONTENT = ['subject', 'summary', 'counterparty', 'external_reference'];

    protected $table = 'correspondence';

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /** @return BelongsTo<Correspondence, $this> */
    public function inReplyTo(): BelongsTo
    {
        return $this->belongsTo(self::class, 'in_reply_to_id');
    }

    /** @return HasMany<Correspondence, $this> */
    public function replies(): HasMany
    {
        return $this->hasMany(self::class, 'in_reply_to_id')->orderBy('registered_on')->orderBy('number');
    }

    /** @return HasMany<CorrespondenceAssignee, $this> */
    public function activeAssignees(): HasMany
    {
        return $this->hasMany(CorrespondenceAssignee::class)->whereNull('removed_at')->orderBy('assigned_at')->orderBy('id');
    }

    /** @return HasMany<CorrespondenceConcern, $this> */
    public function concerns(): HasMany
    {
        return $this->hasMany(CorrespondenceConcern::class)->orderBy('id');
    }

    /** @return HasMany<CorrespondenceComment, $this> */
    public function comments(): HasMany
    {
        return $this->hasMany(CorrespondenceComment::class)->orderBy('created_at')->orderBy('id');
    }

    /** @return HasMany<CorrespondenceAttachment, $this> */
    public function attachments(): HasMany
    {
        return $this->hasMany(CorrespondenceAttachment::class)->orderBy('created_at')->orderBy('id');
    }

    public function isClosed(): bool
    {
        return $this->status === CorrespondenceStatus::Closed;
    }

    public function isOverdue(): bool
    {
        return $this->due_on !== null && ! $this->isClosed() && $this->due_on->lt(now()->startOfDay());
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'direction' => CorrespondenceDirection::class,
            'status' => CorrespondenceStatus::class,
            'year' => 'integer',
            'letter_date' => 'date',
            'registered_on' => 'date',
            'due_on' => 'date',
            'is_confidential' => 'boolean',
            'closed_at' => 'datetime',
            'last_due_reminder_at' => 'datetime',
            'last_overdue_notice_at' => 'datetime',
        ];
    }
}
