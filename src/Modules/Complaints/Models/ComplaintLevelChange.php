<?php

declare(strict_types=1);

namespace Modules\Complaints\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Complaints\Enums\ComplaintChannel;
use Modules\Complaints\Enums\ComplaintLevel;

/**
 * Append-only history of levels and channels: filed, raised, forwarded (manager → Administration), escalated.
 *
 * @property string $id
 * @property string $complaint_id
 * @property ComplaintLevel|null $from_level
 * @property ComplaintLevel $to_level
 * @property ComplaintChannel|null $from_channel
 * @property ComplaintChannel $to_channel
 * @property string|null $actor_user_id null = system
 * @property string $reason filed | raised | forwarded | escalated
 * @property Carbon $occurred_at
 */
#[Fillable(['complaint_id', 'from_level', 'to_level', 'from_channel', 'to_channel', 'actor_user_id', 'reason', 'occurred_at'])]
final class ComplaintLevelChange extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'from_level' => ComplaintLevel::class,
            'to_level' => ComplaintLevel::class,
            'from_channel' => ComplaintChannel::class,
            'to_channel' => ComplaintChannel::class,
            'occurred_at' => 'datetime',
        ];
    }
}
