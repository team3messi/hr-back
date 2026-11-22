<?php

declare(strict_types=1);

namespace Modules\Circulars\Services;

use Illuminate\Support\Facades\Gate;
use Modules\Circulars\Models\Circular;
use Modules\Circulars\Models\CircularRecipient;
use Modules\Identity\Models\User;

/**
 * F3 (Phase 10): what the viewer may do NOW on a circular, from the same CircularPolicy methods the controller uses plus
 * each action's state rule (M-3: never the body; M-4: acknowledging again is an idempotent 200, so the flag stays true).
 * true ⇔ the route would answer 2xx.
 */
final class CircularAbilities
{
    /** @return array{acknowledge: bool, withdraw: bool, view_recipients: bool} */
    public static function for(?User $viewer, Circular $circular): array
    {
        if (! $viewer instanceof User) {
            return ['acknowledge' => false, 'withdraw' => false, 'view_recipients' => false];
        }

        $gate = Gate::forUser($viewer);

        return [
            // AcknowledgeCircular: a recipient, while the circular is not withdrawn.
            'acknowledge' => ! $circular->isWithdrawn() && self::isRecipient($viewer, $circular),
            // WithdrawCircular: the author or circulars.publish_org, once.
            'withdraw' => ! $circular->isWithdrawn() && $gate->allows('withdraw', $circular),
            // ListCircularRecipients: the author or circulars.view_all.
            'view_recipients' => $gate->allows('viewRecipients', $circular),
        ];
    }

    /** Lists load the viewer's own recipient row (`recipients` filtered to them); a single record may query it. */
    private static function isRecipient(User $viewer, Circular $circular): bool
    {
        if ($viewer->employee_id === null) {
            return false;
        }

        if ($circular->relationLoaded('recipients')) {
            return $circular->recipients->contains(fn (CircularRecipient $r): bool => $r->employee_id === $viewer->employee_id);
        }

        return CircularRecipient::query()->where('circular_id', $circular->id)->where('employee_id', $viewer->employee_id)->exists();
    }
}
