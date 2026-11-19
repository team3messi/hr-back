<?php

declare(strict_types=1);

namespace Modules\Complaints\Services;

use Illuminate\Validation\ValidationException;
use Modules\Complaints\Enums\ComplaintChannel;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Models\Complaint;

/**
 * Picks the channel that handles a complaint (Phase 5 plan §1):
 *  - normal → the department manager, unless the complainant manages a department or nobody can handle it there
 *    → Administration;
 *  - confidential → Administration; very confidential → the CEO; owner → the owner;
 *  - when nobody but the complainant or an accused could handle it: normal / confidential → Administration (incl.
 *    the designated director) → the owner channel; very confidential → the owner channel (never Admin/HR).
 */
final readonly class ComplaintRouter
{
    public function __construct(private ComplaintVisibilityService $visibility) {}

    /** @throws ValidationException when not even the owner channel has a handler */
    public function channelFor(Complaint $complaint, ComplaintLevel $level, ?ComplaintChannel $preferred = null): ComplaintChannel
    {
        $preferred ??= $level->initialChannel();

        if ($preferred === ComplaintChannel::DepartmentManager && $complaint->complainant->managedDepartments()->exists()) {
            $preferred = ComplaintChannel::Administration;
        }

        $order = match ($preferred) {
            ComplaintChannel::DepartmentManager => [ComplaintChannel::DepartmentManager, ComplaintChannel::Administration, ComplaintChannel::Owner],
            ComplaintChannel::Administration => [ComplaintChannel::Administration, ComplaintChannel::Owner],
            ComplaintChannel::Ceo, ComplaintChannel::Owner => [$preferred, ComplaintChannel::Owner],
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

        throw ValidationException::withMessages(['level' => __('complaints.no_handler')]);
    }
}
