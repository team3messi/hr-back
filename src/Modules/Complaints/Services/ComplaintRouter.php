<?php

declare(strict_types=1);

namespace Modules\Complaints\Services;

use Illuminate\Validation\ValidationException;
use Modules\Complaints\Enums\ComplaintChannel;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Models\Complaint;

/**
 * Picks the channel that handles a complaint (Phase 5 plan §1, Phase 9 V1–V2):
 *  - normal → the department manager, unless the complainant manages a department or nobody can handle it there
 *    (the manager route never reaches the CEO or the Deputy CEO) → HR;
 *  - confidential → HR; very confidential → the CEO; against the CEO (ceo_accused) → the Deputy CEO alone;
 *  - normal / confidential never go to the CEO or the Deputy CEO (owner decision #1, Phase 9): when no eligible HR
 *    handler exists (incl. the designated director) the complaint is filed and WAITS in the hr channel with no handler;
 *    the director is alerted content-free when they may be told, and an HR member who becomes eligible picks it up;
 *  - very confidential and ceo_accused are never handed to the other executive seat (V20): when the seat is VACANT
 *    (no active CEO / Deputy CEO at all) the complaint is filed and WAITS in that channel, without a handler, until the
 *    seat is filled (visibility is computed live, so the new holder sees it at once); when the seat-holder exists but
 *    can't handle it (the complainant, or accused) filing is refused: very confidential → no_handler, ceo_accused →
 *    contact management directly.
 */
final readonly class ComplaintRouter
{
    public function __construct(private ComplaintVisibilityService $visibility) {}

    /** @throws ValidationException when no channel in the order has a handler */
    public function channelFor(Complaint $complaint, ComplaintLevel $level, ?ComplaintChannel $preferred = null): ComplaintChannel
    {
        $preferred ??= $level->initialChannel();

        if ($preferred === ComplaintChannel::DepartmentManager && $complaint->complainant->managedDepartments()->exists()) {
            $preferred = ComplaintChannel::Hr;
        }

        $order = match ($preferred) {
            ComplaintChannel::DepartmentManager => [ComplaintChannel::DepartmentManager, ComplaintChannel::Hr],
            ComplaintChannel::Hr => [ComplaintChannel::Hr],
            ComplaintChannel::Ceo => [ComplaintChannel::Ceo],
            ComplaintChannel::DeputyCeo => [ComplaintChannel::DeputyCeo],
        };

        $original = $complaint->getAttribute('channel');

        foreach ($order as $channel) {
            $complaint->channel = $channel;

            if ($this->visibility->handlers($complaint) !== []) {
                $complaint->setAttribute('channel', $original);

                return $channel;
            }
        }

        $complaint->setAttribute('channel', $original);

        // Owner decision #1: no eligible HR handler → it waits in the hr channel (never handed to an executive).
        if (in_array($preferred, [ComplaintChannel::DepartmentManager, ComplaintChannel::Hr], true)) {
            return ComplaintChannel::Hr;
        }

        // V20: a vacant executive seat keeps the complaint pending in its own channel.
        if ($this->visibility->seatIsVacant($preferred)) {
            return $preferred;
        }

        if ($preferred === ComplaintChannel::DeputyCeo) {
            throw ValidationException::withMessages(['accused' => __('complaints.contact_management')]);
        }

        throw ValidationException::withMessages(['level' => __('complaints.no_handler')]);
    }
}
