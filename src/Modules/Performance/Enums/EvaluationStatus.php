<?php

declare(strict_types=1);

namespace Modules\Performance\Enums;

enum EvaluationStatus: string
{
    /** Open for the evaluator to fill. */
    case Draft = 'draft';

    /** Submitted by the evaluator: locked (Administration may reopen it until the employee acknowledges). */
    case Submitted = 'submitted';

    /** Seen and acknowledged by the employee: final. */
    case Acknowledged = 'acknowledged';

    /** Left out by the evaluator with a reason (e.g. a full-month leave): not part of completion or the summary. */
    case Excluded = 'excluded';

    /** Counts as done for the completion rule (M1). */
    public function isDone(): bool
    {
        return $this !== self::Draft;
    }
}
