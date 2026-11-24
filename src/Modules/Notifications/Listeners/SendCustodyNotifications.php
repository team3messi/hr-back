<?php

declare(strict_types=1);

namespace Modules\Notifications\Listeners;

use Illuminate\Notifications\DatabaseNotification;
use Modules\Custody\Enums\HolderType;
use Modules\Custody\Events\DamagedReturnDecided;
use Modules\Custody\Events\DamagedReturnRecorded;
use Modules\Custody\Events\InventoryCountSubmitted;
use Modules\Custody\Models\CustodyReturn;
use Modules\Custody\Models\DepartmentCustodyFollower;
use Modules\Custody\Models\InventoryCount;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Notifications\NotificationMessage;
use Modules\Notifications\Notifier;
use Modules\Shared\Services\OwnRecordGuard;
use Modules\Store\Events\HandoverAcknowledgmentDue;
use Modules\Store\Models\Handover;

/**
 * Custody and handover notifications (notifications build, 2026-11-24). Recipients follow each endpoint's own rule;
 * the person who acted is never told about their own action:
 *  - a DAMAGED return recorded → the users who may decide it (custody.write_off, as POST custody-returns/{id}/decision);
 *  - the decision (repaired / written off) → the holder: the employee, or the department's follow-up person and head;
 *  - a department (non-room) count submitted → its reviewers (inventory.manage, as POST inventory-counts/{id}/review:
 *    never whoever counted, signed or follows the department);
 *  - a handover still unacknowledged after the reminder delay → its receiver, at most once a day.
 */
final readonly class SendCustodyNotifications
{
    public function __construct(private Notifier $notifier) {}

    public function damagedReturnRecorded(DamagedReturnRecorded $event): void
    {
        $return = CustodyReturn::query()->with('record.item')->find($event->custodyReturnId);

        if (! $return instanceof CustodyReturn) {
            return;
        }

        $deciders = User::query()->permission(Permission::CustodyWriteOff->value)->where('is_active', true)->get()
            ->reject(fn (User $u): bool => $u->id === $event->actorUserId);

        $this->notifier->send($deciders, $this->returnMessage($return, 'custody_return.awaiting_decision', '/custody'));
    }

    public function damagedReturnDecided(DamagedReturnDecided $event): void
    {
        $return = CustodyReturn::query()->with(['record.item', 'record.holderEmployee.user', 'record.holderDepartment.manager.user'])->find($event->custodyReturnId);

        if (! $return instanceof CustodyReturn) {
            return;
        }

        $record = $return->record;
        $holders = $record->holder_type === HolderType::Employee
            ? collect([$record->holderEmployee?->user])
            : collect([
                DepartmentCustodyFollower::query()->with('employee.user')->where('department_id', $record->holder_department_id)->first()?->employee->user,
                $record->holderDepartment?->manager?->user,
            ]);
        $recipients = $holders->filter(fn (?User $u): bool => $u instanceof User && $u->id !== $event->actorUserId);
        $path = $record->holder_type === HolderType::Employee
            ? '/custody/employees/'.$record->holder_employee_id
            : '/custody/departments/'.$record->holder_department_id;

        $message = $this->returnMessage($return, 'custody_return.decided', $path);
        $decision = is_string($return->decision) ? $return->decision : 'repaired';

        $this->notifier->send($recipients, new NotificationMessage(
            kind: $message->kind,
            titleKey: $message->titleKey,
            bodyKey: $message->bodyKey,
            params: $message->params,
            translatedParams: ['decision' => 'notifications.custody_return.decisions.'.$decision],
            localizedParams: $message->localizedParams,
            subjectType: $message->subjectType,
            subjectId: $message->subjectId,
            urlPath: $message->urlPath,
        ));
    }

    public function countSubmitted(InventoryCountSubmitted $event): void
    {
        $count = InventoryCount::query()->with('department')->find($event->inventoryCountId);

        if (! $count instanceof InventoryCount) {
            return;
        }

        $follower = DepartmentCustodyFollower::query()->where('department_id', $count->department_id)->value('employee_id');
        $reviewers = User::query()->permission(Permission::InventoryManage->value)->where('is_active', true)->get()
            ->reject(fn (User $u): bool => $u->id === $event->actorUserId
                || OwnRecordGuard::same($count->counted_by_employee_id, $u->employee_id)
                || OwnRecordGuard::same($count->signed_by_employee_id, $u->employee_id)
                || OwnRecordGuard::same(is_string($follower) ? $follower : null, $u->employee_id));

        $this->notifier->send($reviewers, new NotificationMessage(
            kind: 'inventory_count.submitted',
            titleKey: 'notifications.inventory_count.submitted.title',
            bodyKey: 'notifications.inventory_count.submitted.body',
            localizedParams: ['department' => ['ar' => $count->department->name_ar, 'en' => $count->department->name_en]],
            subjectType: 'inventory_count',
            subjectId: $count->id,
            urlPath: '/custody/counts/'.$count->id,
        ));
    }

    public function handoverDue(HandoverAcknowledgmentDue $event): void
    {
        $handover = Handover::query()->with('receivedBy.user')->find($event->handoverId);
        $receiver = $handover?->receivedBy->user;

        if (! $handover instanceof Handover || $handover->acknowledged_at !== null || ! $receiver instanceof User) {
            return;
        }

        $remindedToday = DatabaseNotification::query()
            ->where('type', 'handover_reminder.due')
            ->where('notifiable_id', $receiver->id)
            ->where('data->subject_id', $handover->id)
            ->where('created_at', '>=', now()->startOfDay())
            ->exists();

        if ($remindedToday) {
            return;
        }

        $this->notifier->send([$receiver], new NotificationMessage(
            kind: 'handover_reminder.due',
            titleKey: 'notifications.handover_reminder.due.title',
            bodyKey: 'notifications.handover_reminder.due.body',
            params: ['number' => $handover->number],
            subjectType: 'handover',
            subjectId: $handover->id,
            urlPath: '/store/handovers/'.$handover->id,
        ));
    }

    private function returnMessage(CustodyReturn $return, string $kind, string $path): NotificationMessage
    {
        $record = $return->record;

        return new NotificationMessage(
            kind: $kind,
            titleKey: "notifications.{$kind}.title",
            bodyKey: "notifications.{$kind}.body",
            params: ['quantity' => rtrim(rtrim($return->quantity, '0'), '.')],
            localizedParams: ['item' => ['ar' => $record->item->name_ar, 'en' => $record->item->name_en]],
            subjectType: 'custody_return',
            subjectId: $return->id,
            urlPath: $path,
        );
    }
}
