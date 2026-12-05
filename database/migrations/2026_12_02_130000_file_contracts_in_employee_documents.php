<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Modules\Documents\Services\ContractDocuments;
use Modules\Employees\Models\Contract;

/** V50: the files of the contracts that already exist appear in their employees' documents. */
return new class extends Migration
{
    public function up(): void
    {
        $documents = app(ContractDocuments::class);

        Contract::query()->with('photos')->chunkById(100, function ($contracts) use ($documents): void {
            foreach ($contracts as $contract) {
                if ($contract->file_path !== null) {
                    $documents->file($contract, $contract->file_path, $contract->file_original_name ?? 'contract');
                }

                foreach ($contract->photos as $photo) {
                    $documents->file($contract, $photo->file_path, $photo->file_original_name, $photo->position);
                }
            }
        });
    }

    public function down(): void
    {
        // The documents are part of the employees' files: kept.
    }
};
