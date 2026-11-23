<?php

declare(strict_types=1);

namespace Modules\Recruitment\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** R9: an interview note was added: HR is told (never its author, never the text). */
final readonly class InterviewNotesAdded
{
    use Dispatchable;

    public function __construct(public string $candidateId, public string $authorUserId) {}
}
