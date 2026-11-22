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
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Modules\Complaints\Casts\ComplaintEncrypted;
use Modules\Complaints\Enums\ComplaintChannel;
use Modules\Identity\Models\User;

/**
 * G-19 (owner, 2026-11-22): the table is APPEND-ONLY (the database refuses UPDATE / DELETE). A grant row never changes;
 * revoking it inserts a `revocation` row (revokes_delegation_id = the grant). Every query of this model sees GRANTS only
 * (global scope); a grant is revoked when its revocation row exists. The reason is encrypted with the complaints key.
 *
 * A recorded delegation of the CEO channel (by a CEO; owner delegations were removed in Phase 9): the delegate handles
 * that channel's complaints while active. Created and revoked only by the delegator; HR's delegations never apply.
 *
 * @property string $id
 * @property ComplaintChannel $channel ceo (legacy revoked rows may hold 'owner': never loaded, see the global scope)
 * @property string $delegator_user_id
 * @property string $delegate_user_id
 * @property Carbon $starts_on
 * @property Carbon $ends_on
 * @property string $kind grant | revocation
 * @property string|null $revokes_delegation_id
 * @property string|null $reason
 * @property Carbon|null $revoked_at
 * @property string|null $revoked_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $delegator
 * @property-read User $delegate
 * @property-read ComplaintDelegation|null $revocation
 */
#[Fillable(['kind', 'revokes_delegation_id', 'channel', 'delegator_user_id', 'delegate_user_id', 'starts_on', 'ends_on', 'reason', 'revoked_at', 'revoked_by_user_id'])]
#[UseFactory(ComplaintDelegationFactory::class)]
final class ComplaintDelegation extends Model
{
    public const string KIND_GRANT = 'grant';

    public const string KIND_REVOCATION = 'revocation';

    private const string GRANTS = 'grants';

    /** @use HasFactory<ComplaintDelegationFactory> */
    use HasFactory;

    use HasUuids;

    /** Legacy owner-channel rows (all revoked by the Phase 9 migration) have no enum case: they are never loaded. */
    protected static function booted(): void
    {
        self::addGlobalScope('ceo_channel', fn (Builder $query) => $query->where('channel', ComplaintChannel::Ceo->value));
        self::addGlobalScope(self::GRANTS, fn (Builder $query) => $query->where('kind', self::KIND_GRANT));
    }

    /**
     * The revocation row of this grant, if it was revoked.
     *
     * @return HasOne<self, $this>
     */
    public function revocation(): HasOne
    {
        return $this->hasOne(self::class, 'revokes_delegation_id')->withoutGlobalScope(self::GRANTS);
    }

    public function revokedAt(): ?CarbonInterface
    {
        return $this->revocation?->revoked_at;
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
     * A grant without a revocation row, covering the date.
     *
     * @param  Builder<self>  $query
     */
    public function scopeActiveOn(Builder $query, CarbonInterface $date): void
    {
        $day = $date->toDateString();

        $query->whereDoesntHave('revocation')->whereDate('starts_on', '<=', $day)->whereDate('ends_on', '>=', $day);
    }

    protected function casts(): array
    {
        return [
            'channel' => ComplaintChannel::class,
            'starts_on' => 'date',
            'ends_on' => 'date',
            'revoked_at' => 'datetime',
            'reason' => ComplaintEncrypted::class, // G-19: the dedicated complaints key, like other complaint text
        ];
    }
}
