<?php

declare(strict_types=1);

namespace Modules\Requests\Enums;

/** F2: the three views of the unified requests feed. */
enum FeedScope: string
{
    /** The viewer's own requests. */
    case Mine = 'mine';

    /** Requests of the viewer's managed subtree (department heads) or of everyone (the type's view-all permission). */
    case Team = 'team';

    /** Requests with a pending approval step the viewer may decide now (inbox rule, delegations included). */
    case AwaitingMe = 'awaiting_me';
}
