<?php

declare(strict_types=1);

namespace Modules\Recruitment\Console;

use Illuminate\Console\Command;
use Modules\Recruitment\Actions\PurgeCandidates;

/** R7: daily, removes the personal data of candidates rejected more than 6 months ago (the anonymous record stays). */
final class PurgeCandidatesCommand extends Command
{
    /** @var string */
    protected $signature = 'recruitment:purge';

    /** @var string */
    protected $description = 'Purge the personal data of candidates rejected more than 6 months ago';

    public function handle(PurgeCandidates $action): int
    {
        $this->info('Purged: '.$action->handle());

        return self::SUCCESS;
    }
}
