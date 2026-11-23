<?php

declare(strict_types=1);

namespace Modules\Custody\Enums;

/** What an upheld dispute does to its custody (D4): close as "imported in error" (stock back) or transfer it. */
enum ImportDisputeAction: string
{
    case Close = 'close';
    case Transfer = 'transfer';
}
