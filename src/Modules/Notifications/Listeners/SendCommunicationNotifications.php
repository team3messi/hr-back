<?php

declare(strict_types=1);

namespace Modules\Notifications\Listeners;

use Illuminate\Notifications\DatabaseNotification;
use Modules\Circulars\Events\CircularAckReminder;
use Modules\Circulars\Events\CircularPublished;
use Modules\Circulars\Events\CircularWithdrawn;
use Modules\Circulars\Models\Circular;
use Modules\Circulars\Models\CircularRecipient;
use Modules\Contracts\Enums\RenewalStatus;
use Modules\Contracts\Events\RenewalNotice;
use Modules\Contracts\Models\ContractRenewalCase;
use Modules\Contracts\Services\RenewalAccess;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Identity\Events\ProtectedRolesChanged;
use Modules\Identity\Models\User;
use Modules\Memos\Events\IssueStatusChanged;
use Modules\Memos\Models\Issue;
use Modules\Notifications\CurrentManager;
use Modules\Notifications\NotificationMessage;
use Modules\Notifications\Notifier;

/**
 * Letters, contracts, circulars and memos notifications:
 *  - circulars: published / withdrawn → the frozen recipients; acknowledgment reminder → the recipient;
 *  - contract renewals (never to the subject): opened → HR + the decider (Deputy CEO, or the CEO for a Deputy CEO's
 *    case); recommended / remind_administration (decision overdue) → the decider; remind_hr, decided, remind_inform
 *    (informing late, daily) → HR, and the decider once (inform_overdue); informed → the employee;
 *  - issues: status changed → the reporter and their current manager.
 */
final readonly class SendCommunicationNotifications
{
    public function __construct(
        private Notifier $notifier,
        private CurrentManager $managers,
        private RenewalAccess $renewals,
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

        $employeeUser = $case->employee->user;
        $recipients = match ($event->kind) {
            'opened' => [...$this->renewals->preparers($case), ...$this->renewals->deciders($case)],
            'remind_hr', 'decided', 'remind_inform' => $this->renewals->preparers($case),
            'recommended', 'remind_administration' => $this->renewals->deciders($case),
            'informed' => $employeeUser instanceof User && $employeeUser->is_active ? [$employeeUser] : [],
            default => [],
        };

        // V20: the seat that must decide is vacant (no active Deputy CEO, or no active CEO for a Deputy CEO's case): the
        // case stays pending (never handed to the other seat) and the overdue reminder tells HR the seat is vacant.
        if ($event->kind === 'remind_administration' && $recipients === []) {
            $this->notifier->send($this->unique($this->renewals->preparers($case)), $this->renewalMessage($case, 'decision_seat_vacant'));

            return;
        }

        $this->notifier->send($this->unique($recipients), $this->renewalMessage($case, $event->kind));

        // V13: the decider is told ONCE that informing the employee is late.
        if ($event->kind === 'remind_inform' && ! DatabaseNotification::query()->where('type', 'contract_renewal.inform_overdue')->where('data->subject_id', $case->id)->exists()) {
            $this->notifier->send($this->unique($this->renewals->deciders($case)), $this->renewalMessage($case, 'inform_overdue'));
        }
    }

    /**
     * V20: a decision seat was filled (ceo / deputy_ceo granted) → the new holder is told once, content-free, how many
     * renewal cases now wait for their decision. Idempotent: nothing while an unread copy is still in their inbox.
     */
    public function seatFilled(ProtectedRolesChanged $event): void
    {
        if (array_intersect($event->added, [Role::Ceo->value, Role::DeputyCeo->value]) === []) {
            return;
        }

        $user = User::query()->find($event->userId);

        if (! $user instanceof User || ! $user->is_active) {
            return;
        }

        $waiting = ContractRenewalCase::query()->where('status', RenewalStatus::AwaitingDecision)->get()
            ->filter(fn (ContractRenewalCase $case): bool => $this->renewals->canDecide($user, $case))
            ->count();

        $unread = DatabaseNotification::query()->where('notifiable_id', $user->id)->where('type', 'contract_renewal.seat_waiting')->whereNull('read_at')->exists();

        if ($waiting === 0 || $unread) {
            return;
        }

        $this->notifier->send([$user], new NotificationMessage(
            kind: 'contract_renewal.seat_waiting',
            titleKey: 'notifications.contract_renewal.seat_waiting.title',
            bodyKey: 'notifications.contract_renewal.seat_waiting.body',
            params: ['count' => $waiting],
            urlPath: '/contract-renewals?status=awaiting_decision',
        ));
    }

    private function renewalMessage(ContractRenewalCase $case, string $kind): NotificationMessage
    {
        return new NotificationMessage(
            kind: "contract_renewal.{$kind}",
            titleKey: "notifications.contract_renewal.{$kind}.title",
            bodyKey: "notifications.contract_renewal.{$kind}.body",
            params: ['ends_on' => $case->ends_on->toDateString(), 'due' => $case->decision_due_on->toDateString()],
            translatedParams: array_filter([
                'decision' => $case->decision === null ? null : "contracts.decisions.{$case->decision}",
                'recommendation' => $case->hr_recommendation === null ? null : "contracts.decisions.{$case->hr_recommendation}",
            ]),
            localizedParams: ['employee' => $this->names($case->employee)],
            subjectType: 'contract_renewal_case',
            subjectId: $case->id,
            urlPath: $kind === 'informed' ? '/profile/contracts' : "/contract-renewals/{$case->id}",
        );
    }

    /**
     * @param  list<User>  $users
     * @return list<User>
     */
    private function unique(array $users): array
    {
        return array_values(collect($users)->unique('id')->all());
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

    /** @return array{ar: string, en: string|null} */
    private function names(Employee $employee): array
    {
        return ['ar' => $employee->full_name_ar, 'en' => $employee->full_name_en];
    }
}
