<?php

declare(strict_types=1);

namespace Modules\Workflow\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Modules\Workflow\Actions\RerouteAbsentApprovers;

#[Signature('workflow:reroute-absent')]
#[Description('Re-route pending department-manager steps whose manager is absent without a delegate, inactive or replaced (R19)')]
final class RerouteAbsentApproversCommand extends Command
{
    public function handle(RerouteAbsentApprovers $action): int
    {
        $result = $action->handle();
        $this->info("Rerouted: {$result['rerouted']}.");

        if ($result['failed'] > 0) {
            $this->error("Failed: {$result['failed']} (reported).");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
