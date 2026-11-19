<?php

declare(strict_types=1);

namespace Modules\Memos\Enums;

/** §7: a leave memo becomes a leave request; a problem memo becomes a tracked issue. */
enum MemoType: string
{
    case Leave = 'leave';
    case Problem = 'problem';
}
