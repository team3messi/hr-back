<?php

declare(strict_types=1);

namespace Modules\Store\Models;

use Database\Factories\HandoverFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Requests\Contracts\HasAttachments;
use Modules\Requests\Models\RequestAttachment;
use Modules\Shared\Concerns\Auditable;
use Modules\Store\Enums\HandoverKind;
use Modules\Store\Enums\RecipientType;
use Modules\Store\Policies\HandoverPolicy;

/**
 * The numbered handover record (محضر استلام, K2): what was handed over to an employee or a department, received by
 * one employee who acknowledges it in the app. Optional scan of the paper-signed record (attachments).
 *
 * @property string $id
 * @property string $number
 * @property string|null $item_request_id
 * @property RecipientType $recipient_type
 * @property string|null $recipient_employee_id
 * @property string|null $recipient_department_id
 * @property string $received_by_employee_id
 * @property string|null $handed_over_by_user_id
 * @property Carbon $handed_over_at
 * @property string|null $reason
 * @property string|null $notes
 * @property Carbon|null $acknowledged_at
 * @property string|null $acknowledged_by_user_id
 * @property string|null $transferred_from_custody_id
 * @property string|null $store_import_id the workbook import that recorded it
 * @property bool $acknowledged_on_paper imported: signed on paper, recorded by the importer
 * @property HandoverKind $kind store (moves stock) | registration (R4-2: no stock)
 * @property string|null $room_id the room a department handover places the custody in (R4)
 * @property-read User|null $handedOverBy
 * @property-read Employee|null $recipientEmployee
 * @property-read Department|null $recipientDepartment
 * @property-read Employee $receivedBy
 * @property-read ItemRequest|null $itemRequest
 */
#[Fillable([
    'number', 'item_request_id', 'recipient_type', 'recipient_employee_id', 'recipient_department_id',
    'received_by_employee_id', 'handed_over_by_user_id', 'handed_over_at', 'reason', 'notes', 'acknowledged_at',
    'acknowledged_by_user_id', 'transferred_from_custody_id', 'store_import_id', 'acknowledged_on_paper',
    'kind', 'room_id',
])]
#[UseFactory(HandoverFactory::class)]
#[UsePolicy(HandoverPolicy::class)]
final class Handover extends Model implements HasAttachments
{
    use Auditable;

    /** @use HasFactory<HandoverFactory> */
    use HasFactory;

    use HasUuids;

    /** @return HasMany<HandoverLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(HandoverLine::class)->orderBy('created_at')->orderBy('id');
    }

    /** @return BelongsTo<ItemRequest, $this> */
    public function itemRequest(): BelongsTo
    {
        return $this->belongsTo(ItemRequest::class);
    }

    /** @return BelongsTo<Employee, $this> */
    public function recipientEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'recipient_employee_id')->withTrashed();
    }

    /** @return BelongsTo<Department, $this> */
    public function recipientDepartment(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'recipient_department_id');
    }

    /** @return BelongsTo<Employee, $this> */
    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'received_by_employee_id')->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function handedOverBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handed_over_by_user_id');
    }

    /** @return MorphMany<RequestAttachment, $this> */
    public function attachments(): MorphMany
    {
        return $this->morphMany(RequestAttachment::class, 'attachable');
    }

    public function attachmentOwner(): Employee
    {
        return $this->receivedBy;
    }

    public function attachmentsVisibleTo(User $user): bool
    {
        return $this->isVisibleTo($user);
    }

    /**
     * The recipient employee, the receiving employee, a manager of the recipient (employee subtree, or the
     * department itself), store.view_all and custody.view_all.
     */
    public function isVisibleTo(User $user): bool
    {
        if ($user->can(Permission::StoreViewAll->value) || $user->can(Permission::CustodyViewAll->value)) {
            return true;
        }

        $viewer = $user->employee;

        if ($viewer === null) {
            return false;
        }

        if ($viewer->id === $this->received_by_employee_id || $viewer->id === $this->recipient_employee_id) {
            return true;
        }

        if ($this->recipient_type === RecipientType::Employee) {
            $recipient = $this->recipientEmployee;

            return $recipient instanceof Employee && $viewer->isManagerOf($recipient);
        }

        return in_array($this->recipient_department_id, $viewer->managedDepartmentSubtreeIds(), true);
    }

    protected function casts(): array
    {
        return [
            'recipient_type' => RecipientType::class,
            'kind' => HandoverKind::class,
            'handed_over_at' => 'datetime',
            'acknowledged_at' => 'datetime',
            'acknowledged_on_paper' => 'boolean',
        ];
    }
}
