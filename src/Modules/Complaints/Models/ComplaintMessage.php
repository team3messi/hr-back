<?php

declare(strict_types=1);

namespace Modules\Complaints\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Complaints\Casts\ComplaintEncrypted;
use Modules\Complaints\Enums\MessageAudience;
use Modules\Identity\Models\User;

/**
 * A comment on a complaint (append-only, encrypted body). Shared = complainant + handlers; internal = handlers only.
 *
 * @property string $id
 * @property string $complaint_id
 * @property string $author_user_id
 * @property MessageAudience $audience
 * @property string $body
 * @property Carbon|null $created_at
 * @property-read User|null $author
 */
#[Fillable(['complaint_id', 'author_user_id', 'audience', 'body', 'created_at'])]
#[Hidden(['body'])]
final class ComplaintMessage extends Model
{
    use HasUuids;

    public const ?string UPDATED_AT = null;

    /** @return BelongsTo<Complaint, $this> */
    public function complaint(): BelongsTo
    {
        return $this->belongsTo(Complaint::class);
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_user_id');
    }

    protected function casts(): array
    {
        return [
            'audience' => MessageAudience::class,
            'body' => ComplaintEncrypted::class, // H-22: the dedicated complaints key
        ];
    }
}
