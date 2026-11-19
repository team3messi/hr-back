<?php

declare(strict_types=1);

namespace Modules\Complaints\Enums;

/** How a user sees one complaint (ComplaintVisibility::viewerRole). */
enum ViewerRole: string
{
    /** Sees nothing: 404, absent from lists, counts and notifications. */
    case None = 'none';

    /** The employee who filed it: status, level, a role label, shared messages, closing note, own attachments. */
    case Complainant = 'complainant';

    /** A current handler of its current channel: everything, including internal messages and the access log. */
    case Handler = 'handler';

    /** A person the outcome was disclosed to after closing: status + closing note only. */
    case Disclosed = 'disclosed';
}
