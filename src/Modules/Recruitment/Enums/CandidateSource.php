<?php

declare(strict_types=1);

namespace Modules\Recruitment\Enums;

/** R5: where the candidate came from. */
enum CandidateSource: string
{
    case Referral = 'referral';
    case Advert = 'advert';
    case Other = 'other';
}
