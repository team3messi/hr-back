<?php

declare(strict_types=1);

namespace Modules\Memos\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Identity\Models\User;
use Modules\Memos\Enums\IssueStatus;

/**
 * @property string $id
 * @property string $issue_id
 * @property IssueStatus|null $from_status
 * @property IssueStatus $to_status
 * @property string|null $note
 * @property string|null $changed_by_user_id
 * @property Carbon $created_at
 */
#[Fillable(['issue_id', 'from_status', 'to_status', 'note', 'changed_by_user_id', 'created_at'])]
final class IssueStatusChange extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['from_status' => IssueStatus::class, 'to_status' => IssueStatus::class];
    }

    /** @return BelongsTo<User, $this> */
    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by_user_id');
    }
}
