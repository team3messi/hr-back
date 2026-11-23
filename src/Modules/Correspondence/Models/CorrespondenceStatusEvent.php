<?php

declare(strict_types=1);

namespace Modules\Correspondence\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One status change of a letter (history).
 *
 * @property string $id
 * @property string $correspondence_id
 * @property string|null $from_status
 * @property string $to_status
 * @property string $actor_user_id
 * @property Carbon $occurred_at
 */
#[Fillable(['correspondence_id', 'from_status', 'to_status', 'actor_user_id', 'occurred_at'])]
final class CorrespondenceStatusEvent extends Model
{
    use HasUuids;

    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['occurred_at' => 'datetime'];
    }
}
