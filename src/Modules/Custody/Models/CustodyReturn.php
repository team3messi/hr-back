<?php

declare(strict_types=1);

namespace Modules\Custody\Models;

use Database\Factories\CustodyReturnFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Custody\Enums\ReturnCondition;
use Modules\Identity\Models\User;
use Modules\Shared\Concerns\Auditable;

/**
 * An item given back to the store (K3). Good → back to stock (stock_movement_id set). Damaged → not to stock,
 * waiting for Administration's decision (repaired → back to stock; or written off).
 *
 * @property string $id
 * @property string $custody_record_id
 * @property string $quantity decimal(12,3)
 * @property ReturnCondition $condition
 * @property Carbon $returned_at
 * @property string|null $received_by_user_id
 * @property string|null $stock_movement_id
 * @property string|null $notes
 * @property string|null $decision repaired | written_off (damaged returns, decided by Administration)
 * @property string|null $decided_by_user_id
 * @property Carbon|null $decided_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read CustodyRecord $record
 */
#[Fillable(['custody_record_id', 'quantity', 'condition', 'returned_at', 'received_by_user_id', 'stock_movement_id', 'notes', 'decision', 'decided_by_user_id', 'decided_at'])]
#[UseFactory(CustodyReturnFactory::class)]
final class CustodyReturn extends Model
{
    use Auditable;

    /** @use HasFactory<CustodyReturnFactory> */
    use HasFactory;

    use HasUuids;

    /** @return BelongsTo<CustodyRecord, $this> */
    public function record(): BelongsTo
    {
        return $this->belongsTo(CustodyRecord::class, 'custody_record_id');
    }

    /** @return BelongsTo<User, $this> */
    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id');
    }

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'condition' => ReturnCondition::class,
            'returned_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }
}
