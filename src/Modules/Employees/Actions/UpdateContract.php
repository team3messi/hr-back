<?php

declare(strict_types=1);

namespace Modules\Employees\Actions;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Modules\Documents\Services\ContractDocuments;
use Modules\Employees\Models\Contract;
use Modules\Employees\Models\Employee;
use Modules\Employees\Services\ContractRules;
use Modules\Employees\Services\PrivateFiles;
use Throwable;

/**
 * Edits a contract; the rules are checked against the resulting values. A new file replaces the
 * reference to the old one (the old file is kept on disk: data is never destroyed).
 */
final readonly class UpdateContract
{
    public function __construct(
        private ContractRules $rules,
        private PrivateFiles $files,
        private ContractDocuments $documents,
    ) {}

    /**
     * @param  array<string, mixed>  $data  validated UpdateContractRequest data, without the file
     */
    public function handle(Contract $contract, array $data, ?UploadedFile $file): Contract
    {
        $storedPath = null;

        try {
            return $this->update($contract, $data, $file, $storedPath);
        } catch (Throwable $e) {
            if ($storedPath !== null) {
                $this->files->delete($storedPath);
            }

            throw $e;
        }
    }

    /** @param  array<string, mixed>  $data */
    private function update(Contract $contract, array $data, ?UploadedFile $file, ?string &$storedPath): Contract
    {
        return DB::transaction(function () use ($contract, $data, $file, &$storedPath): Contract {
            Employee::query()->whereKey($contract->employee_id)->lockForUpdate()->first();

            $contract->fill($data);

            $this->rules->assert(
                $contract->employee_id,
                $contract->type,
                $contract->starts_on,
                $contract->ends_on,
                $contract->id,
            );

            if ($file !== null) {
                $storedPath = $this->files->store($file, "contracts/{$contract->employee_id}");
                $contract->fill([
                    'file_path' => $storedPath,
                    'file_original_name' => $file->getClientOriginalName(),
                ]);
            }

            $contract->save();

            // V50: a new signed copy appears in the employee's documents (the replaced one stays there as history).
            if ($file !== null && $contract->file_path !== null) {
                $this->documents->file($contract, $contract->file_path, $file->getClientOriginalName());
            }

            return $contract;
        });
    }
}
