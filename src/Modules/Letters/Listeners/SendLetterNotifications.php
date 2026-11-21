<?php

declare(strict_types=1);

namespace Modules\Letters\Listeners;

use Modules\Identity\Enums\Permission;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Letters\Events\ThankYouLetterIssued;
use Modules\Letters\Events\WarningAwaitingProposal;
use Modules\Letters\Events\WarningDecided;
use Modules\Letters\Events\WarningDismissed;
use Modules\Letters\Events\WarningInformed;
use Modules\Letters\Events\WarningProposed;
use Modules\Letters\Events\WarningRecommended;
use Modules\Letters\Events\WarningRecorded;
use Modules\Letters\Events\WarningResponded;
use Modules\Letters\Models\ThankYouLetter;
use Modules\Letters\Models\Warning;
use Modules\Letters\Policies\LetterAccess;
use Modules\Notifications\NotificationMessage;
use Modules\Notifications\Notifier;

/**
 * Letters notifications (in-app + email, in each recipient's language). Warning texts carry no incident details:
 * only the employee's name for staff, the due date for the employee, and a link.
 *  - thank-you issued → the employee (acknowledge);
 *  - warning recommended → HR; recorded → the employee (respond by …); responded / window closed → HR;
 *    proposed → the Deputy CEO (warnings.decide); decided → HR; informed → the employee (+ the recommending manager: status only).
 */
final readonly class SendLetterNotifications
{
    public function __construct(private Notifier $notifier) {}

    public function thankYouIssued(ThankYouLetterIssued $event): void
    {
        $letter = ThankYouLetter::query()->with('employee.user')->find($event->letterId);
        $user = $letter?->employee->user;

        if ($letter instanceof ThankYouLetter && $user instanceof User) {
            $this->notifier->send([$user], $this->message('thank_you_issued', 'thank_you_letter', $letter->id, '/thank-you-letters/'.$letter->id, ['number' => $letter->number ?? '']));
        }
    }

    public function recommended(WarningRecommended $event): void
    {
        $this->toStaff($event->warningId, Permission::WarningsManage, 'warning_recommended');
    }

    public function recorded(WarningRecorded $event): void
    {
        $warning = $this->warning($event->warningId);
        $user = $warning?->employee->user;

        if ($warning instanceof Warning && $user instanceof User) {
            $this->notifier->send([$user], $this->message('warning_recorded', 'warning', $warning->id, '/warnings/'.$warning->id, ['due' => $warning->response_due_on?->toDateString() ?? '']));
        }
    }

    public function responded(WarningResponded $event): void
    {
        $this->toStaff($event->warningId, Permission::WarningsManage, 'warning_responded');
    }

    public function awaitingProposal(WarningAwaitingProposal $event): void
    {
        $this->toStaff($event->warningId, Permission::WarningsManage, 'warning_window_closed');
    }

    public function proposed(WarningProposed $event): void
    {
        $warning = $this->warning($event->warningId);

        // A case about the Deputy CEO is decided by the CEO (owner decision): tell the CEO instead.
        if ($warning instanceof Warning && app(LetterAccess::class)->subjectIsDeputyCeo($warning)) {
            $ceos = User::role(Role::Ceo->value)->where('is_active', true)->get();
            $this->notifier->send($ceos, $this->message('warning_proposed', 'warning', $warning->id, '/warnings/'.$warning->id, ['employee' => $warning->employee->full_name_ar]));

            return;
        }

        $this->toStaff($event->warningId, Permission::WarningsDecide, 'warning_proposed');
    }

    public function decided(WarningDecided $event): void
    {
        $this->toStaff($event->warningId, Permission::WarningsManage, 'warning_decided');
    }

    public function informed(WarningInformed $event): void
    {
        $warning = $this->warning($event->warningId);

        if (! $warning instanceof Warning) {
            return;
        }

        $employee = $warning->employee->user;

        if ($employee instanceof User) {
            $this->notifier->send([$employee], $this->message('warning_informed', 'warning', $warning->id, '/warnings/'.$warning->id));
        }

        $recommender = $warning->recommendedBy?->user;

        if ($recommender instanceof User) {
            $this->notifier->send([$recommender], $this->message('warning_closed_for_recommender', 'warning', $warning->id, '/warnings/'.$warning->id, ['employee' => $warning->employee->full_name_ar]));
        }
    }

    /** Only the recommending manager is told (with the reason); never the employee. */
    public function dismissed(WarningDismissed $event): void
    {
        $warning = $this->warning($event->warningId);
        $recommender = $warning?->recommendedBy?->user;

        if ($warning instanceof Warning && $recommender instanceof User) {
            $this->notifier->send([$recommender], $this->message('warning_dismissed', 'warning', $warning->id, '/warnings/'.$warning->id, ['employee' => $warning->employee->full_name_ar]));
        }
    }

    private function toStaff(string $warningId, Permission $permission, string $kind): void
    {
        $warning = $this->warning($warningId);

        if (! $warning instanceof Warning) {
            return;
        }

        $staff = User::permission($permission->value)->where('is_active', true)->get()
            ->filter(fn (User $user): bool => $user->employee_id !== $warning->employee_id);

        $this->notifier->send($staff, $this->message($kind, 'warning', $warning->id, '/warnings/'.$warning->id, ['employee' => $warning->employee->full_name_ar]));
    }

    private function warning(string $id): ?Warning
    {
        return Warning::query()->with(['employee.user', 'recommendedBy.user'])->find($id);
    }

    /** @param  array<string, string>  $params */
    private function message(string $kind, string $subjectType, string $subjectId, string $url, array $params = []): NotificationMessage
    {
        return new NotificationMessage(
            kind: $kind,
            titleKey: "letters.notifications.{$kind}.title",
            bodyKey: "letters.notifications.{$kind}.body",
            params: $params,
            subjectType: $subjectType,
            subjectId: $subjectId,
            urlPath: $url,
        );
    }
}
