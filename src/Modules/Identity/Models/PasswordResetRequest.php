<?php

declare(strict_types=1);

namespace Modules\Identity\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Identity\Enums\PasswordResetRequestKind;
use Modules\Identity\Enums\PasswordResetRequestStatus;
use Modules\Shared\Concerns\Auditable;

/**
 * H-01 (owner, option B): a password reset for an account WITHOUT an email address needs two people; so does a FIRST
 * email for an account that has already logged in (G-44). HR (or whoever
 * V7 allows) submits it; an active CEO or Deputy CEO approves it, and the one-time password is shown ONCE to the
 * APPROVER, never to the requester. No secret is stored. Audited.
 *
 * @property string $id
 * @property string $user_id
 * @property string $requested_by_user_id
 * @property PasswordResetRequestKind $kind
 * @property string|null $email G-44: the requested first address (kind first_email)
 * @property string|null $reason
 * @property PasswordResetRequestStatus $status
 * @property string|null $decided_by_user_id
 * @property Carbon|null $decided_at
 * @property string|null $decision_note
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $user
 * @property-read User $requestedBy
 */
#[Fillable(['user_id', 'requested_by_user_id', 'kind', 'email', 'reason', 'status', 'decided_by_user_id', 'decided_at', 'decision_note'])]
final class PasswordResetRequest extends Model
{
    use Auditable;
    use HasUuids;

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }

    /** @return list<string> */
    public function auditExcluded(): array
    {
        return ['reason', 'decision_note'];
    }

    /** @return BelongsTo<User, $this> */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id');
    }

    protected function casts(): array
    {
        return [
            'kind' => PasswordResetRequestKind::class,
            'status' => PasswordResetRequestStatus::class,
            'decided_at' => 'datetime',
        ];
    }
}
