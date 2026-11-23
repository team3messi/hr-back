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
 * @property string $id
 * @property string $correspondence_id
 * @property string $author_user_id
 * @property string $body
 * @property Carbon|null $created_at
 * @property-read User $author
 */
#[Fillable(['correspondence_id', 'author_user_id', 'body'])]
final class CorrespondenceComment extends Model
{
    use HasUuids;

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_user_id');
    }
}
