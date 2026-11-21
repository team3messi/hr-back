<?php

declare(strict_types=1);

namespace Modules\Complaints\Models;

use Carbon\CarbonInterface;
use Database\Factories\ComplaintDelegationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Complaints\Enums\ComplaintChannel;
use Modules\Identity\Models\User;

/**
 * A recorded delegation of the CEO channel (by a CEO; owner delegations were removed in Phase 9): the delegate handles
 * that channel's complaints while active. Created and revoked only by the delegator; HR's delegations never apply.
 *
 * @property string $id
 * @property ComplaintChannel $channel ceo (legacy revoked rows may hold 'owner': never loaded, see the global scope)
 * @property string $delegator_user_id
 * @property string $delegate_user_id
 * @property Carbon $starts_on
 * @property Carbon $ends_on
 * @property string|null $reason
 * @property Carbon|null $revoked_at
 * @property string|null $revoked_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $delegator
 * @property-read User $delegate
 */
#[Fillable(['channel', 'delegator_user_id', 'delegate_user_id', 'starts_on', 'ends_on', 'reason', 'revoked_at', 'revoked_by_user_id'])]
#[UseFactory(ComplaintDelegationFactory::class)]
final class ComplaintDelegation extends Model
{
    /** @use HasFactory<ComplaintDelegationFactory> */
    use HasFactory;

    use HasUuids;

    /** Legacy owner-channel rows (all revoked by the Phase 9 migration) have no enum case: they are never loaded. */
    protected static function booted(): void
    {
        self::addGlobalScope('ceo_channel', fn (Builder $query) => $query->where('channel', ComplaintChannel::Ceo->value));
    }

    /** @return BelongsTo<User, $this> */
    public function delegator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'delegator_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function delegate(): BelongsTo
    {
        return $this->belongsTo(User::class, 'delegate_user_id');
    }

    /**
     * Not revoked and covering the date.
     *
     * @param  Builder<self>  $query
     */
    public function scopeActiveOn(Builder $query, CarbonInterface $date): void
    {
        $day = $date->toDateString();

        $query->whereNull('revoked_at')->whereDate('starts_on', '<=', $day)->whereDate('ends_on', '>=', $day);
    }

    protected function casts(): array
    {
        return [
            'channel' => ComplaintChannel::class,
            'starts_on' => 'date',
            'ends_on' => 'date',
            'revoked_at' => 'datetime',
        ];
    }
}
