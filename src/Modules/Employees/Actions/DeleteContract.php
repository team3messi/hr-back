<?php

declare(strict_types=1);

namespace Modules\Employees\Actions;

use Modules\Employees\Models\Contract;

/** Soft delete (logged by the audit trail); the record and its file are kept. */
final class DeleteContract
{
    public function handle(Contract $contract): void
    {
        $contract->delete();
    }
}
