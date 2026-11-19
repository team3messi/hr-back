<?php

declare(strict_types=1);

namespace Modules\Shared\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;

/**
 * One immutable audit entry. The table is append-only (enforced by a PostgreSQL trigger):
 * entries can never be updated or deleted.
 *
 * @property string $id
 * @property Carbon $occurred_at
 * @property string|null $actor_user_id
 * @property AuditAction $action
 * @property string|null $subject_type
 * @property string|null $subject_id
 * @property array<string, mixed>|null $old_values
 * @property array<string, mixed>|null $new_values
 * @property array<string, mixed>|null $meta
 * @property string|null $ip_address
 * @property string|null $user_agent
 */
#[Table('audit_logs')]
#[Unguarded]
#[WithoutTimestamps]
final class AuditLog extends Model
{
    use HasUuids;

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'action' => AuditAction::class,
            'old_values' => 'array',
            'new_values' => 'array',
            'meta' => 'array',
        ];
    }
}
