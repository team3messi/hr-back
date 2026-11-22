<?php

declare(strict_types=1);

namespace Modules\Complaints\Services;

use Modules\Complaints\Enums\ComplaintChannel;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Models\Complaint;

/**
 * F3 flags of a complaint (PHASE_10_PLAN §2, §6b): `true` exactly when the matching route would succeed now for this
 * viewer. M-1 / §2 item 4: they depend only on what the viewer already sees: the viewer role (in the resource), the
 * status and the level; `forward` (handler-only) on the channel, which handlers see. Never on the parties, the
 * minimum level, the handler's identity or the history, so the complainant's flags are the same on every channel.
 */
final class ComplaintAbilities
{
    /** Every key, in the §6b order (present on every complaint resource, for every viewer). */
    public const array KEYS = ['raise', 'forward', 'take', 'assign', 'close', 'disclose', 'messages', 'attachments', 'view_messages', 'view_attachments', 'view_access_log'];

    /** @return array{raise: bool, forward: bool, take: bool, assign: bool, close: bool, disclose: bool, messages: bool, attachments: bool, view_messages: bool, view_attachments: bool, view_access_log: bool} */
    public static function for(Complaint $complaint, ViewerRole $role): array
    {
        $handler = $role === ViewerRole::Handler;
        $participant = $handler || $role === ViewerRole::Complainant;
        $open = ! $complaint->isClosed();

        return [
            // A raise is to a stricter level; ceo_accused only comes from the forced rules, so from very_confidential
            // (or higher) there is nothing left to raise to.
            'raise' => $participant && $open && ComplaintLevel::VeryConfidential->isAbove($complaint->level),
            'forward' => $handler && $open && $complaint->channel === ComplaintChannel::DepartmentManager,
            'take' => $handler && $open,
            'assign' => $handler && $open, // a handler may always (re)assign to a current handler, themselves included
            'close' => $handler && $open,
            'disclose' => $handler && ! $open,
            'messages' => $participant && $open,
            'attachments' => $participant && $open,
            'view_messages' => $participant,
            'view_attachments' => $participant,
            'view_access_log' => $handler,
        ];
    }
}
