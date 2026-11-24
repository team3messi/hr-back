<?php

declare(strict_types=1);

namespace Modules\Calendar\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * The pending part of a schedule override was decided: `approved`, `rejected` (with a note) or `withdrawn`. Carries a
 * snapshot (the override may be gone, e.g. a rejected new override or an approved deletion) for the requester's notice.
 */
final readonly class ScheduleOverrideDecided implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public const string APPROVED = 'approved';

    public const string REJECTED = 'rejected';

    public const string WITHDRAWN = 'withdrawn';

    /**
     * @param  string  $kind  ScheduleOverridePending::CREATE | CHANGES | DELETION
     */
    public function __construct(
        public string $overrideId,
        public bool $stillExists,
        public string $outcome,
        public string $kind,
        public ?string $requesterUserId,
        public ?string $actorUserId,
        public string $nameAr,
        public ?string $nameEn,
        public ?string $note = null,
    ) {}
}
