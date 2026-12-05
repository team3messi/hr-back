<?php

declare(strict_types=1);

namespace Modules\Employees\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Documents\Services\ContractDocuments;
use Modules\Employees\Models\Contract;

/** Soft delete (logged by the audit trail); the record and its file are kept. */
final readonly class DeleteContract
{
    public function __construct(private ContractDocuments $documents) {}

    public function handle(Contract $contract): void
    {
        DB::transaction(function () use ($contract): void {
            $this->documents->withdraw($contract); // V50
            $contract->delete();
        });
    }
}
