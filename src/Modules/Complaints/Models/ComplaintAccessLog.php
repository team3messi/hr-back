<?php

declare(strict_types=1);

namespace Modules\Complaints\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Complaints\Enums\ComplaintAccessAction;
use Modules\Identity\Models\User;

/**
 * Append-only record of every authorized read or action on a complaint (§13.2-7). Metadata only, never content.
 *
 * @property string $id
 * @property string|null $complaint_id null only for delegation grants / revocations (G-19)
 * @property string|null $user_id
 * @property ComplaintAccessAction $action
 * @property array<string, mixed>|null $meta
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property Carbon $occurred_at
 * @property-read User|null $user
 */
#[Fillable(['complaint_id', 'user_id', 'action', 'meta', 'ip_address', 'user_agent', 'occurred_at'])]
final class ComplaintAccessLog extends Model
{
    use HasUuids;

    public $timestamps = false;

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected function casts(): array
    {
        return [
            'action' => ComplaintAccessAction::class,
            'meta' => 'array',
            'occurred_at' => 'datetime',
        ];
    }
}
