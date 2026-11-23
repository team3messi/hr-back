<?php

declare(strict_types=1);

namespace Modules\Notifications\Listeners;

use Illuminate\Notifications\DatabaseNotification;
use Modules\Custody\Enums\CustodyStatus;
use Modules\Custody\Enums\HolderType;
use Modules\Custody\Events\InventoryCountDue;
use Modules\Custody\Events\InventoryCountOverdue;
use Modules\Custody\Events\InventoryCountReminder;
use Modules\Custody\Models\CustodyRecord;
use Modules\Custody\Models\DepartmentCustodyFollower;
use Modules\Custody\Models\InventoryCount;
use Modules\Employees\Events\EmployeeTerminated;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Notifications\NotificationMessage;
use Modules\Notifications\Notifier;
use Modules\Store\Events\HandoverRecorded;
use Modules\Store\Events\ItemRequestReadyForHandover;
use Modules\Store\Events\StockBelowMinimum;
use Modules\Store\Models\Handover;
use Modules\Store\Models\ItemRequest;
use Modules\Store\Models\StoreItem;
use Modules\Store\Services\Decimal;
use Modules\Workflow\Services\ApproverResolver;

/**
 * Phase 4 notifications (store + custody, K2, K6, K7, K9):
 *  - ItemRequestReadyForHandover → active storekeepers;
 *  - HandoverRecorded → the person who must acknowledge receipt (and the requester when different);
 *  - StockBelowMinimum → storekeepers + HR;
 *  - InventoryCountDue / InventoryCountReminder → the department's follow-up person, else its manager;
 *  - InventoryCountOverdue → HR, once per count;
 *  - EmployeeTerminated with open personal custody → storekeepers + HR (a warning, not a block).
 */
final readonly class SendStoreNotifications
{
    public function __construct(
        private Notifier $notifier,
        private ApproverResolver $resolver,
    ) {}

    public function readyForHandover(ItemRequestReadyForHandover $event): void
    {
        $request = ItemRequest::query()->with('employee')->find($event->itemRequestId);

        if (! $request instanceof ItemRequest) {
            return;
        }

        $this->notifier->send($this->usersWithRole(Role::Storekeeper), new NotificationMessage(
            kind: 'store.ready_for_handover',
            titleKey: 'notifications.store.ready_for_handover.title',
            bodyKey: 'notifications.store.ready_for_handover.body',
            localizedParams: ['requester' => $this->names($request->employee)],
            subjectType: 'item_request',
            subjectId: $request->id,
            urlPath: "/store/requests/{$request->id}",
        ));
    }

    public function handoverRecorded(HandoverRecorded $event): void
    {
        $handover = Handover::query()->with(['receivedBy.user', 'itemRequest.employee.user'])->find($event->handoverId);

        if (! $handover instanceof Handover) {
            return;
        }

        $recipients = array_values(array_filter([
            $handover->receivedBy->user,
            $handover->itemRequest?->employee->user,
        ], fn (?User $user): bool => $user instanceof User));

        $this->notifier->send($recipients, new NotificationMessage(
            kind: 'store.handover_recorded',
            titleKey: 'notifications.store.handover_recorded.title',
            bodyKey: 'notifications.store.handover_recorded.body',
            params: ['number' => $handover->number],
            subjectType: 'handover',
            subjectId: $handover->id,
            urlPath: "/store/handovers/{$handover->id}",
        ));
    }

    public function stockBelowMinimum(StockBelowMinimum $event): void
    {
        $item = StoreItem::query()->find($event->itemId);

        if (! $item instanceof StoreItem) {
            return;
        }

        $this->notifier->send([...$this->usersWithRole(Role::Storekeeper), ...$this->usersWithRole(Role::Hr)], new NotificationMessage(
            kind: 'store.stock_below_minimum',
            titleKey: 'notifications.store.stock_below_minimum.title',
            bodyKey: 'notifications.store.stock_below_minimum.body',
            params: ['current' => Decimal::display($event->currentStock), 'minimum' => Decimal::display($event->minStock)],
            localizedParams: ['item' => ['ar' => $item->name_ar, 'en' => $item->name_en]],
            subjectType: 'store_item',
            subjectId: $item->id,
            urlPath: "/store/items/{$item->id}",
        ));
    }

    public function countDue(InventoryCountDue $event): void
    {
        $this->notifyCounter($event->inventoryCountId, 'custody.count_due');
    }

    /** Once per day per count, however often the job runs. */
    public function countReminder(InventoryCountReminder $event): void
    {
        $sentToday = DatabaseNotification::query()
            ->where('type', 'custody.count_reminder')
            ->where('data->subject_id', $event->inventoryCountId)
            ->where('created_at', '>=', now()->startOfDay())
            ->exists();

        if (! $sentToday) {
            $this->notifyCounter($event->inventoryCountId, 'custody.count_reminder');
        }
    }

    public function countOverdue(InventoryCountOverdue $event): void
    {
        $count = InventoryCount::query()->with('department')->find($event->inventoryCountId);

        $alreadySent = DatabaseNotification::query()
            ->where('type', 'custody.count_overdue')
            ->where('data->subject_id', $event->inventoryCountId)
            ->exists();

        if (! $count instanceof InventoryCount || $alreadySent) {
            return;
        }

        $this->notifier->send($this->usersWithRole(Role::Hr), $this->countMessage($count, 'custody.count_overdue'));
    }

    public function employeeTerminated(EmployeeTerminated $event): void
    {
        $this->followerVacant($event->employeeId);

        $employee = Employee::query()->withTrashed()->find($event->employeeId);
        $open = CustodyRecord::query()
            ->where('holder_type', HolderType::Employee)
            ->where('holder_employee_id', $event->employeeId)
            ->where('status', CustodyStatus::Open)
            ->count();

        if (! $employee instanceof Employee || $open === 0) {
            return;
        }

        $this->notifier->send([...$this->usersWithRole(Role::Storekeeper), ...$this->usersWithRole(Role::Hr)], new NotificationMessage(
            kind: 'custody.terminated_with_custody',
            titleKey: 'notifications.custody.terminated_with_custody.title',
            bodyKey: 'notifications.custody.terminated_with_custody.body',
            params: ['count' => $open],
            localizedParams: ['employee' => $this->names($employee)],
            subjectType: 'employee',
            subjectId: $employee->id,
            urlPath: "/custody/employees/{$employee->id}",
        ));
    }

    /** K7/K9: a terminated follow-up person leaves the role vacant → tell each department's manager to appoint another. */
    private function followerVacant(string $employeeId): void
    {
        $followings = DepartmentCustodyFollower::query()->with(['employee', 'department.manager.user'])->where('employee_id', $employeeId)->get();

        foreach ($followings as $following) {
            $manager = $following->department->manager;

            if (! $manager instanceof Employee || ! $manager->user instanceof User) {
                continue;
            }

            $this->notifier->send([$manager->user], new NotificationMessage(
                kind: 'custody.follower_vacant',
                titleKey: 'notifications.custody.follower_vacant.title',
                bodyKey: 'notifications.custody.follower_vacant.body',
                localizedParams: [
                    'employee' => $this->names($following->employee),
                    'department' => ['ar' => $following->department->name_ar, 'en' => $following->department->name_en],
                ],
                subjectType: 'department',
                subjectId: $following->department_id,
                urlPath: "/custody/departments/{$following->department_id}",
            ));
        }
    }

    /**
     * The count's counter: the department's follow-up person, else its manager (when usable). A room count (R6): the
     * room's responsible (Room::responsibleEmployeeId: its own responsible, else the follower, else the head).
     */
    private function notifyCounter(string $countId, string $kind): void
    {
        $count = InventoryCount::query()->with(['department.manager.user', 'room'])->find($countId);

        if (! $count instanceof InventoryCount) {
            return;
        }

        if ($count->room !== null) {
            $responsibleId = $count->room->responsibleEmployeeId();
            $responsible = $responsibleId === null ? null : Employee::query()->with('user')->find($responsibleId);

            if ($responsible instanceof Employee && $responsible->user instanceof User) {
                $this->notifier->send([$responsible->user], $this->countMessage($count, $kind));
            }

            return;
        }

        $follower = DepartmentCustodyFollower::query()->with('employee.user')->where('department_id', $count->department_id)->first();
        $counter = $follower instanceof DepartmentCustodyFollower && $this->resolver->isUsable($follower->employee)
            ? $follower->employee
            : $count->department->manager;

        if ($counter instanceof Employee && $counter->user instanceof User) {
            $this->notifier->send([$counter->user], $this->countMessage($count, $kind));
        }
    }

    private function countMessage(InventoryCount $count, string $kind): NotificationMessage
    {
        return new NotificationMessage(
            kind: $kind,
            titleKey: "notifications.{$kind}.title",
            bodyKey: "notifications.{$kind}.body",
            params: ['due' => $count->due_on->toDateString()],
            localizedParams: ['department' => ['ar' => $count->department->name_ar, 'en' => $count->department->name_en]],
            subjectType: 'inventory_count',
            subjectId: $count->id,
            urlPath: "/custody/counts/{$count->id}",
        );
    }

    /** @return list<User> */
    private function usersWithRole(Role $role): array
    {
        return array_values(User::role($role->value)->where('is_active', true)->get()->all());
    }

    /** @return array{ar: string, en: string|null} */
    private function names(Employee $employee): array
    {
        return ['ar' => $employee->full_name_ar, 'en' => $employee->full_name_en];
    }
}
