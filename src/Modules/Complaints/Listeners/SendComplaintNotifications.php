<?php

declare(strict_types=1);

namespace Modules\Complaints\Listeners;

use Modules\Complaints\Enums\ComplaintEvent;
use Modules\Complaints\Enums\MessageAudience;
use Modules\Complaints\Events\ComplaintClosed;
use Modules\Complaints\Events\ComplaintDisclosed;
use Modules\Complaints\Events\ComplaintFiled;
use Modules\Complaints\Events\ComplaintMessagePosted;
use Modules\Complaints\Events\ComplaintOverdue;
use Modules\Complaints\Events\ComplaintRouted;
use Modules\Complaints\Models\Complaint;
use Modules\Complaints\Models\ComplaintMessage;
use Modules\Complaints\Notifications\ComplaintNotifier;

/**
 * Content-free complaint notifications (worker 4). Every event carries ids only and is dispatched after commit.
 *
 * - message by the complainant → the current handlers (HandlerUpdate);
 * - shared message by a handler → the complainant (ComplainantUpdate); internal note → every other current handler;
 * - routing events (filed, forwarded, raised, assigned, escalated) → NeedsAttention for the current handlers;
 * - before every core event, in-app notifications of people who can no longer open the complaint are removed;
 * - closed → the complainant; disclosed → the disclosed people; overdue → per ComplaintEvent::Overdue.
 */
final readonly class SendComplaintNotifications
{
    public function __construct(private ComplaintNotifier $notifier) {}

    public function messagePosted(ComplaintMessagePosted $event): void
    {
        $complaint = Complaint::query()->find($event->complaintId);
        $message = ComplaintMessage::query()->find($event->messageId);

        if (! $complaint instanceof Complaint || ! $message instanceof ComplaintMessage) {
            return;
        }

        $byComplainant = $message->author_user_id === $complaint->submitted_by_user_id;

        if (! $byComplainant && $message->audience === MessageAudience::Shared) {
            $this->notifier->notify($complaint, ComplaintEvent::ComplainantUpdate, $message->author_user_id);

            return;
        }

        // The complainant wrote → the assigned handler (or the pool). A handler wrote an internal note → every OTHER
        // current handler (the author, often the assigned one, is skipped; nobody when they are alone).
        $this->notifier->notify(
            $complaint,
            ComplaintEvent::HandlerUpdate,
            $message->author_user_id,
            $byComplainant ? null : ComplaintEvent::NeedsAttention,
        );
    }

    public function filed(ComplaintFiled $event): void
    {
        $this->changed($event->complaintId, ComplaintEvent::NeedsAttention, $event->actorUserId);
    }

    public function routed(ComplaintRouted $event): void
    {
        $this->changed($event->complaintId, ComplaintEvent::NeedsAttention, $event->actorUserId);
    }

    public function closed(ComplaintClosed $event): void
    {
        $this->changed($event->complaintId, ComplaintEvent::Closed, $event->actorUserId);
    }

    public function disclosed(ComplaintDisclosed $event): void
    {
        $this->changed($event->complaintId, ComplaintEvent::Disclosed, $event->actorUserId);
    }

    public function overdue(ComplaintOverdue $event): void
    {
        $this->changed($event->complaintId, ComplaintEvent::Overdue, $event->actorUserId);
    }

    private function changed(string $complaintId, ComplaintEvent $complaintEvent, ?string $actorUserId): void
    {
        $complaint = Complaint::query()->find($complaintId);

        if (! $complaint instanceof Complaint) {
            return;
        }

        // Every change can take access away (forward, raise, assignment, escalation, closing): drop the in-app
        // notifications of whoever can no longer open the complaint, then notify the new recipients.
        $this->notifier->purgeStale($complaint);
        $this->notifier->notify($complaint, $complaintEvent, $actorUserId);

        if ($complaintEvent === ComplaintEvent::NeedsAttention) {
            $this->notifier->alertUnhandled($complaint);
        }
    }
}
