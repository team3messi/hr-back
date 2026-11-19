<?php

declare(strict_types=1);

namespace Modules\Workflow\Enums;

/** Request types that go through an approval chain (one chain per type, E9). */
enum RequestType: string
{
    case Leave = 'leave';
    case AdministrativeNeed = 'administrative_need';
    case FingerprintCorrection = 'fingerprint_correction';
    case StoreItem = 'store_item';
    case Memo = 'memo';
}
