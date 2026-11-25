<?php

declare(strict_types=1);

namespace Modules\Store\Models;

use Database\Factories\ItemRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use LogicException;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Shared\Concerns\Auditable;
use Modules\Store\Enums\ItemRequestStatus;
use Modules\Store\Events\ItemRequestReadyForHandover;
use Modules\Store\Policies\ItemRequestPolicy;
use Modules\Store\Services\Decimal;
use Modules\Workflow\Contracts\Approvable;
use Modules\Workflow\Contracts\SummarizesForInbox;
use Modules\Workflow\Enums\RequestType;
use Modules\Workflow\Enums\StepStatus;
use Modules\Workflow\Models\ApprovalInstance;
use Modules\Workflow\Models\ApprovalInstanceStep;
use Modules\Workflow\Services\StepAuthority;

/**
 * A store item request (K1, K5) on the approval engine (request type store_item: department manager →
 * HR). Personal, or for a department's shared custody (for_department_id). The HR step may
 * lower line quantities before approving; nothing leaves the stock until a handover.
 *
 * @property string $id
 * @property string|null $number G-36: IR-YYYY-NNNN (sequential per year)
 * @property string $employee_id
 * @property string|null $for_department_id
 * @property string|null $reason
 * @property ItemRequestStatus $status
 * @property string|null $submitted_by_user_id
 * @property string|null $close_note
 * @property Carbon|null $created_at
 * @property-read Employee $employee
 * @property-read Department|null $forDepartment
 * @property-read ApprovalInstance|null $approvalInstance
 */
#[Fillable(['number', 'employee_id', 'for_department_id', 'reason', 'status', 'submitted_by_user_id', 'close_note'])]
#[UseFactory(ItemRequestFactory::class)]
#[UsePolicy(ItemRequestPolicy::class)]
final class ItemRequest extends Model implements Approvable, SummarizesForInbox
{
    use Auditable;

    /** @use HasFactory<ItemRequestFactory> */
    use HasFactory;

    use HasUuids;

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    /** @return BelongsTo<Department, $this> */
    public function forDepartment(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'for_department_id');
    }

    /** @return BelongsTo<User, $this> */
    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by_user_id');
    }

    /** @return HasMany<ItemRequestLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(ItemRequestLine::class)->orderBy('created_at')->orderBy('id');
    }

    /** @return HasMany<Handover, $this> */
    public function handovers(): HasMany
    {
        return $this->hasMany(Handover::class)->orderBy('handed_over_at');
    }

    /** @return MorphOne<ApprovalInstance, $this> */
    public function approvalInstance(): MorphOne
    {
        return $this->morphOne(ApprovalInstance::class, 'subject');
    }

    public function isShared(): bool
    {
        return $this->for_department_id !== null;
    }

    // ----- Approvable -----

    public function requesterEmployee(): Employee
    {
        return $this->employee;
    }

    public function requestType(): RequestType
    {
        return RequestType::StoreItem;
    }

    /** Unlowered lines are approved as requested; when every line ends at 0 there is nothing to hand over (closed). */
    public function onFinalApproval(object $instance): void
    {
        $this->instanceOf($instance);

        // Same lock order as LowerItemRequestLines (request row, then lines): no deadlock, no stale lines.
        $locked = self::query()->whereKey($this->id)->lockForUpdate()->firstOrFail();

        if ($locked->status !== ItemRequestStatus::Pending) {
            throw ValidationException::withMessages(['request' => __('store.request_not_pending')]);
        }

        $anything = false;

        foreach ($this->lines()->get() as $line) {
            if ($line->quantity_approved === null) {
                $line->forceFill(['quantity_approved' => $line->quantity_requested])->save();
            }

            $anything = $anything || Decimal::cmp($line->quantity_approved ?? '0', '0') > 0;
        }

        $this->forceFill(['status' => $anything ? ItemRequestStatus::Approved : ItemRequestStatus::Closed])->save();

        if ($anything) {
            ItemRequestReadyForHandover::dispatch($this->id);
        }
    }

    public function onRejected(object $instance): void
    {
        $this->instanceOf($instance);
        $this->forceFill(['status' => ItemRequestStatus::Rejected])->save();
    }

    /** Only a pending request can be withdrawn; nothing was taken from the stock yet. */
    public function onCancelled(object $instance): void
    {
        $this->instanceOf($instance);

        if ($this->status !== ItemRequestStatus::Pending) {
            throw ValidationException::withMessages(['request' => __('store.request_not_pending')]);
        }

        $this->forceFill(['status' => ItemRequestStatus::Cancelled])->save();
    }

    /**
     * The employee, the submitter, store.view_all, a current manager of the employee (subtree), and anyone who
     * decided a step or may decide the pending one.
     */
    public function isVisibleTo(User $user): bool
    {
        if ($user->employee_id === $this->employee_id
            || $user->id === $this->submitted_by_user_id
            || $user->can(Permission::StoreViewAll->value)
            || ($user->employee?->isManagerOf($this->employee) ?? false)) {
            return true;
        }

        $instance = $this->approvalInstance;

        if (! $instance instanceof ApprovalInstance) {
            return false;
        }

        $authority = app(StepAuthority::class);

        return $instance->steps->contains(fn (ApprovalInstanceStep $step): bool => $step->decided_by_user_id === $user->id
            || ($step->status === StepStatus::Pending && $authority->actingAs($user, $step) !== null));
    }

    private function instanceOf(object $instance): ApprovalInstance
    {
        if (! $instance instanceof ApprovalInstance) {
            throw new LogicException('Item requests are decided by the approval engine only.');
        }

        return $instance;
    }

    protected function casts(): array
    {
        return ['status' => ItemRequestStatus::class];
    }

    /** @return list<string> */
    public static function inboxRelations(): array
    {
        return ['lines'];
    }

    public function inboxReference(): ?string
    {
        return $this->number;
    }

    /** "<n> items". */
    public function inboxTitle(?User $viewer): string
    {
        $count = $this->lines->count();

        return __($count === 1 ? 'workflow.inbox.one_item' : 'workflow.inbox.items', ['count' => $count]);
    }
}
