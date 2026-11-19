<?php

declare(strict_types=1);

namespace Modules\Memos\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

final readonly class IssueStatusChanged implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public string $issueId) {}
}
