<?php

declare(strict_types=1);

namespace Modules\Training\Services;

use Illuminate\Support\Str;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Notifications\NotificationMessage;
use Modules\Notifications\Notifications\InAppNotification;
use Modules\Training\Models\Training;

/**
 * T8: HR (active training.manage holders, never the submitter) is told of a new submission; the employee of the
 * decision, with the reason when rejected. Nothing for the head.
 */
final class TrainingNotifier
{
    public function submitted(Training $training, User $submitter): void
    {
        $recipients = User::query()->permission(Permission::TrainingManage->value)
            ->where('is_active', true)
            ->whereKeyNot($submitter->id)
            ->get();

        foreach ($recipients as $user) {
            $this->send($user, $training, 'training_submitted', 'training.notifications.submitted', [
                'employee' => $training->employee->full_name_ar,
                'course' => $training->course_name,
            ], '/trainings/'.$training->id);
        }
    }

    public function approved(Training $training): void
    {
        $this->toEmployee($training, 'training_approved', 'training.notifications.approved', ['course' => $training->course_name]);
    }

    public function rejected(Training $training): void
    {
        $this->toEmployee($training, 'training_rejected', 'training.notifications.rejected', [
            'course' => $training->course_name,
            'reason' => (string) $training->rejection_reason,
        ]);
    }

    /** @param  array<string, string>  $params */
    private function toEmployee(Training $training, string $kind, string $key, array $params): void
    {
        $user = User::query()->where('employee_id', $training->employee_id)->where('is_active', true)->first();

        if ($user instanceof User) {
            $this->send($user, $training, $kind, $key, $params, '/me/trainings/'.$training->id);
        }
    }

    /** @param  array<string, string>  $params */
    private function send(User $user, Training $training, string $kind, string $key, array $params, string $url): void
    {
        $notification = new InAppNotification(new NotificationMessage(
            kind: $kind,
            titleKey: $key.'_title',
            bodyKey: $key.'_body',
            params: $params,
            subjectType: 'training',
            subjectId: $training->id,
            urlPath: $url,
        ));
        $notification->id = Str::uuid7()->toString();
        $user->notify($notification);
    }
}
