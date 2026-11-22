<?php

declare(strict_types=1);

namespace Modules\Identity\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Rotating refresh token, sent to the browser only in an HttpOnly cookie. Only its sha256 is stored.
 * Every login starts a new family; every refresh rotates the token inside the same family.
 * The access tokens of a family are Sanctum tokens named "access:{family_id}".
 *
 * @property string $id
 * @property string $user_id
 * @property string $family_id
 * @property string $token_hash
 * @property Carbon|null $last_used_at
 * @property Carbon|null $rotated_at
 * @property Carbon|null $revoked_at
 * @property Carbon|null $family_started_at G-35: the password login that started the family (null: legacy, use created_at)
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $user
 */
#[Fillable(['user_id', 'family_id', 'token_hash', 'last_used_at', 'rotated_at', 'revoked_at', 'ip_address', 'user_agent', 'family_started_at'])]
final class RefreshToken extends Model
{
    use HasUuids;
    use MassPrunable;

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** G-35: when the family's password login happened (legacy rows: this row's creation). */
    public function familyStart(): Carbon
    {
        return $this->family_started_at ?? $this->created_at ?? now();
    }

    /** Last activity: the last refresh, or the creation for a token never used. */
    public function lastActivity(): Carbon
    {
        return $this->last_used_at ?? $this->created_at ?? now();
    }

    /**
     * Rows whose last activity is older than the inactivity window can never be used again
     * (`php artisan model:prune`).
     *
     * @return Builder<self>
     */
    public function prunable(): Builder
    {
        $cutoff = now()->subDays(config()->integer('hr.auth.refresh_inactivity_days'));

        return self::query()->whereRaw('coalesce(last_used_at, created_at) < ?', [$cutoff]);
    }

    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
            'rotated_at' => 'datetime',
            'revoked_at' => 'datetime',
            'family_started_at' => 'datetime',
        ];
    }
}
