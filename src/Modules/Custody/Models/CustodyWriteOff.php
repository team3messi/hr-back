<?php

declare(strict_types=1);

namespace Modules\Custody\Models;

use Database\Factories\CustodyWriteOffFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Identity\Models\User;
use Modules\Shared\Concerns\Auditable;

/**
 * A write-off by Administration (K3/K8, reason required): from custody (lost, or a damaged return), no stock
 * movement since the item already left the stock. No financial charge in v1.
 *
 * @property string $id
 * @property string|null $custody_record_id
 * @property string|null $custody_return_id set when Administration writes off a DAMAGED return (already counted by the return)
 * @property string $item_id
 * @property string $quantity decimal(12,3)
 * @property string $reason
 * @property string|null $approved_by_user_id
 * @property Carbon $occurred_at
 * @property string|null $stock_movement_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['custody_record_id', 'custody_return_id', 'item_id', 'quantity', 'reason', 'approved_by_user_id', 'occurred_at', 'stock_movement_id'])]
#[UseFactory(CustodyWriteOffFactory::class)]
final class CustodyWriteOff extends Model
{
    use Auditable;

    /** @use HasFactory<CustodyWriteOffFactory> */
    use HasFactory;

    use HasUuids;

    /** @return BelongsTo<CustodyRecord, $this> */
    public function record(): BelongsTo
    {
        return $this->belongsTo(CustodyRecord::class, 'custody_record_id');
    }

    /** @return BelongsTo<User, $this> */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'occurred_at' => 'datetime',
        ];
    }
}
