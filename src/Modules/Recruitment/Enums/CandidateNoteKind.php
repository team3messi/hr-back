<?php

declare(strict_types=1);

namespace Modules\Recruitment\Enums;

/** R3: interview notes (HR and the hiring head) and general notes (HR only). */
enum CandidateNoteKind: string
{
    case Interview = 'interview';
    case General = 'general';
}
