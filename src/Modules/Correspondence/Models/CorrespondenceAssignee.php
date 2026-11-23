<?php

declare(strict_types=1);

namespace Modules\Correspondence\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Identity\Models\User;

/**
 * An assignment of a letter to a user; `removed_at` ends the access at once and keeps the row as history.
 *
 * @property string $id
 * @property string $correspondence_id
 * @property string $user_id
 * @property string $assigned_by_user_id
 * @property Carbon $assigned_at
 * @property string|null $removed_by_user_id
 * @property Carbon|null $removed_at
 * @property-read User $user
 */
#[Fillable(['correspondence_id', 'user_id', 'assigned_by_user_id', 'assigned_at', 'removed_by_user_id', 'removed_at'])]
final class CorrespondenceAssignee extends Model
{
    use HasUuids;

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['assigned_at' => 'datetime', 'removed_at' => 'datetime'];
    }
}
