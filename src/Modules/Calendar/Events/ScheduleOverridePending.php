<?php

declare(strict_types=1);

namespace Modules\Calendar\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A schedule override waits for a second person (H-31 / H-32): a new override (`create`), a proposed edit of an applied
 * one (`changes`) or a deletion (`deletion`). Ids only; the approvers are computed from the override after commit.
 */
final readonly class ScheduleOverridePending implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public const string CREATE = 'create';

    public const string CHANGES = 'changes';

    public const string DELETION = 'deletion';

    public function __construct(public string $overrideId, public string $kind, public ?string $requesterUserId) {}
}
