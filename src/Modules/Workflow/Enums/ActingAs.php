<?php

declare(strict_types=1);

namespace Modules\Workflow\Enums;

/** Why a user may decide a pending step. */
enum ActingAs: string
{
    /** The manager the step is assigned to. */
    case Assignee = 'assignee';

    /** The assigned manager's active delegate today (acts on behalf of the manager, R18). */
    case Delegate = 'delegate';

    /** A user holding the step's role (e.g. hr, administration). */
    case Role = 'role';
}
