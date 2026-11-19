<?php

declare(strict_types=1);

namespace Modules\Notifications\Listeners;

use Modules\Circulars\Events\CircularAckReminder;
use Modules\Circulars\Events\CircularPublished;
use Modules\Circulars\Events\CircularWithdrawn;
use Modules\Circulars\Models\Circular;
use Modules\Circulars\Models\CircularRecipient;
use Modules\Contracts\Events\RenewalNotice;
use Modules\Contracts\Models\ContractRenewalCase;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Memos\Events\IssueStatusChanged;
use Modules\Memos\Models\Issue;
use Modules\Notifications\CurrentManager;
use Modules\Notifications\NotificationMessage;
use Modules\Notifications\Notifier;

/**
 * Phase 7 notifications:
 *  - circulars: published / withdrawn → the frozen recipients; acknowledgment reminder → the recipient;
 *  - contract renewals: opened → HR + Administration; remind_hr → HR; remind_administration → Administration;
 *    decided → HR; informed → the employee;
 *  - issues: status changed → the reporter and their current manager.
 */
final readonly class SendCommunicationNotifications
{
    public function __construct(
        private Notifier $notifier,
        private CurrentManager $managers,
    ) {}

    public function circularPublished(CircularPublished $event): void
    {
        $this->circular($event->circularId, 'published');
    }

    public function circularWithdrawn(CircularWithdrawn $event): void
    {
        $this->circular($event->circularId, 'withdrawn');
    }

    public function circularAckReminder(CircularAckReminder $event): void
    {
        $recipient = CircularRecipient::query()->with(['circular', 'employee.user'])->find($event->recipientId);
        $user = $recipient?->employee->user;

        if (! $recipient instanceof CircularRecipient || ! $user instanceof User || $recipient->acknowledged_at !== null) {
            return;
        }

        $this->notifier->send([$user], $this->circularMessage($recipient->circular, 'ack_reminder'));
    }

    public function renewal(RenewalNotice $event): void
    {
        $case = ContractRenewalCase::query()->with('employee.user')->find($event->caseId);

        if (! $case instanceof ContractRenewalCase) {
            return;
        }

        $recipients = match ($event->kind) {
            'opened' => [...$this->withPermission(Permission::ContractRenewalsManage), ...$this->withPermission(Permission::ContractRenewalsDecide)],
            'remind_hr', 'decided' => $this->withPermission(Permission::ContractRenewalsManage),
            'remind_administration' => $this->withPermission(Permission::ContractRenewalsDecide),
            'informed' => $case->employee->user instanceof User && $case->employee->user->is_active ? [$case->employee->user] : [],
            default => [],
        };

        $informed = $event->kind === 'informed';

        $this->notifier->send(array_values(array_unique($recipients, SORT_REGULAR)), new NotificationMessage(
            kind: "contract_renewal.{$event->kind}",
            titleKey: "notifications.contract_renewal.{$event->kind}.title",
            bodyKey: "notifications.contract_renewal.{$event->kind}.body",
            params: ['ends_on' => $case->ends_on->toDateString(), 'due' => $case->decision_due_on->toDateString()],
            translatedParams: $case->decision === null ? [] : ['decision' => "contracts.decisions.{$case->decision}"],
            localizedParams: ['employee' => $this->names($case->employee)],
            subjectType: 'contract_renewal_case',
            subjectId: $case->id,
            urlPath: $informed ? '/profile/contracts' : "/contract-renewals/{$case->id}",
        ));
    }

    public function issueStatusChanged(IssueStatusChanged $event): void
    {
        $issue = Issue::query()->with('reporter.user')->find($event->issueId);

        if (! $issue instanceof Issue) {
            return;
        }

        $manager = $this->managers->of($issue->reporter);
        $recipients = array_values(array_filter(
            [$issue->reporter->user, $manager?->user],
            fn (?User $u): bool => $u instanceof User && $u->is_active,
        ));

        $this->notifier->send($recipients, new NotificationMessage(
            kind: 'issue.status_changed',
            titleKey: 'notifications.issue.status_changed.title',
            bodyKey: $issue->status_note === null ? 'notifications.issue.status_changed.body' : 'notifications.issue.status_changed.body_with_note',
            params: array_filter(['number' => $issue->number, 'title' => $issue->title, 'note' => $issue->status_note], fn (?string $v): bool => $v !== null),
            translatedParams: ['status' => "memos.issue_statuses.{$issue->status->value}"],
            subjectType: 'issue',
            subjectId: $issue->id,
            urlPath: "/issues/{$issue->id}",
        ));
    }

    private function circular(string $circularId, string $kind): void
    {
        $circular = Circular::query()->find($circularId);

        if (! $circular instanceof Circular) {
            return;
        }

        $users = User::query()->where('is_active', true)
            ->whereIn('employee_id', CircularRecipient::query()->select('employee_id')->where('circular_id', $circular->id))
            ->get();

        $this->notifier->send($users, $this->circularMessage($circular, $kind));
    }

    private function circularMessage(Circular $circular, string $kind): NotificationMessage
    {
        $bodyKey = $kind === 'published' && $circular->requires_acknowledgment ? 'body_ack' : 'body';

        return new NotificationMessage(
            kind: "circular.{$kind}",
            titleKey: "notifications.circular.{$kind}.title",
            bodyKey: "notifications.circular.{$kind}.{$bodyKey}",
            params: ['number' => $circular->number, 'title' => $circular->title],
            subjectType: 'circular',
            subjectId: $circular->id,
            urlPath: "/circulars/{$circular->id}",
        );
    }

    /** @return list<User> */
    private function withPermission(Permission $permission): array
    {
        return array_values(User::permission($permission->value)->where('is_active', true)->get()->all());
    }

    /** @return array{ar: string, en: string|null} */
    private function names(Employee $employee): array
    {
        return ['ar' => $employee->full_name_ar, 'en' => $employee->full_name_en];
    }
}
