<?php

declare(strict_types=1);

namespace Modules\Custody\Models;

use Database\Factories\CustodyRecordFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Modules\Custody\Enums\CustodyCondition;
use Modules\Custody\Enums\CustodyStatus;
use Modules\Custody\Enums\HolderType;
use Modules\Custody\Services\InventoryCountOpener;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Shared\Concerns\Auditable;
use Modules\Store\Models\HandoverLine;
use Modules\Store\Models\StoreItem;
use Modules\Store\Models\StoreItemUnit;

/**
 * A returnable item (a quantity, or one serial unit) in someone's custody (ST3/ST4): an employee's personal custody
 * or a department's shared custody, opened by a handover line and closed by a return, a write-off or a transfer.
 *
 * @property string $id
 * @property string $item_id
 * @property string|null $unit_id
 * @property string $quantity decimal(12,3)
 * @property HolderType $holder_type
 * @property string|null $holder_employee_id
 * @property string|null $holder_department_id
 * @property string $handover_line_id
 * @property CustodyStatus $status
 * @property Carbon $opened_at
 * @property Carbon|null $closed_at
 * @property string|null $closed_by_user_id
 * @property string|null $close_reason
 * @property string|null $room_id the room (department custody only, R3); null = no room yet
 * @property CustodyCondition|null $condition room custody (R5); null for personal custody
 * @property string|null $serial free-text serial of a registered item (R5)
 * @property string|null $notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read StoreItem $item
 * @property-read StoreItemUnit|null $unit
 * @property-read HandoverLine $handoverLine
 * @property-read Employee|null $holderEmployee
 * @property-read Department|null $holderDepartment
 * @property-read Room|null $room
 */
#[Fillable(['item_id', 'unit_id', 'quantity', 'holder_type', 'holder_employee_id', 'holder_department_id', 'handover_line_id', 'status', 'opened_at', 'closed_at', 'closed_by_user_id', 'close_reason', 'room_id', 'condition', 'serial', 'notes'])]
#[UseFactory(CustodyRecordFactory::class)]
final class CustodyRecord extends Model
{
    use Auditable;

    /** @use HasFactory<CustodyRecordFactory> */
    use HasFactory;

    use HasUuids;

    /** @return BelongsTo<StoreItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(StoreItem::class, 'item_id');
    }

    /** @return BelongsTo<StoreItemUnit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(StoreItemUnit::class, 'unit_id');
    }

    /** @return BelongsTo<HandoverLine, $this> */
    public function handoverLine(): BelongsTo
    {
        return $this->belongsTo(HandoverLine::class, 'handover_line_id');
    }

    /** @return HasMany<CustodyWriteOff, $this> */
    public function writeOffs(): HasMany
    {
        return $this->hasMany(CustodyWriteOff::class)->orderBy('occurred_at');
    }

    /** @return BelongsTo<Employee, $this> */
    public function holderEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'holder_employee_id')->withTrashed();
    }

    /** @return BelongsTo<Department, $this> */
    public function holderDepartment(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'holder_department_id');
    }

    /** @return BelongsTo<Room, $this> */
    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class, 'room_id');
    }

    /** @return BelongsTo<User, $this> */
    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by_user_id');
    }

    /** @return HasMany<InventoryCountLine, $this> */
    public function countLines(): HasMany
    {
        return $this->hasMany(InventoryCountLine::class);
    }

    /** @return HasMany<CustodyReturn, $this> */
    public function returns(): HasMany
    {
        return $this->hasMany(CustodyReturn::class)->orderBy('returned_at');
    }

    /** V49: shared custody added to a room or department while its count is open joins that count. */
    protected static function booted(): void
    {
        self::created(fn (CustodyRecord $record) => app(InventoryCountOpener::class)->join($record));
    }

    public function isOpen(): bool
    {
        return $this->status === CustodyStatus::Open;
    }

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'holder_type' => HolderType::class,
            'status' => CustodyStatus::class,
            'condition' => CustodyCondition::class,
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }
}
