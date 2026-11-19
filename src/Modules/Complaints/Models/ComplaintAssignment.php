<?php

declare(strict_types=1);

namespace Modules\Complaints\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * History of who handled a complaint: taken by a pool member, assigned, or given to the escalation director.
 *
 * @property string $id
 * @property string $complaint_id
 * @property string $user_id
 * @property string|null $assigned_by_user_id
 * @property string $kind taken | assigned | escalation
 * @property Carbon $started_at
 * @property Carbon|null $ended_at
 */
#[Fillable(['complaint_id', 'user_id', 'assigned_by_user_id', 'kind', 'started_at', 'ended_at'])]
final class ComplaintAssignment extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }
}
