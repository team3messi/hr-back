<?php

declare(strict_types=1);

namespace Modules\Complaints\Enums;

/** Events that notify someone (ComplaintVisibility::recipients); notifications are content-free. */
enum ComplaintEvent: string
{
    /** Filed or moved to a new channel (forward, raise, escalation, assignment): → the current handlers. */
    case NeedsAttention = 'needs_attention';

    /** A handler wrote a shared message, or the status changed: → the complainant. */
    case ComplainantUpdate = 'complainant_update';

    /** The complainant wrote a message: → the current handlers. */
    case HandlerUpdate = 'handler_update';

    /** Closed: → the complainant. */
    case Closed = 'closed';

    /** Overdue: N / CF → the escalation director; VC / OW → the current handlers (reminder). */
    case Overdue = 'overdue';

    /** Disclosed after closing: → the disclosed people. */
    case Disclosed = 'disclosed';
    /** An HR-channel complaint with no eligible handler: the director is told content-free (owner decision #1). */
    case Unhandled = 'unhandled';
}
