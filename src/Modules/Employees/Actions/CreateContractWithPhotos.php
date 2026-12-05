<?php

declare(strict_types=1);

namespace Modules\Employees\Actions;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Modules\Documents\Services\ContractDocuments;
use Modules\Employees\Enums\EmploymentType;
use Modules\Employees\Models\Contract;
use Modules\Employees\Models\Employee;
use Modules\Employees\Services\PrivateFiles;
use Throwable;

/**
 * A contract with its photos in one transaction (same rules as CreateContract: end date, no overlap). When anything
 * fails, nothing is stored: the files written so far are removed.
 */
final readonly class CreateContractWithPhotos
{
    public function __construct(
        private CreateContract $create,
        private PrivateFiles $files,
        private ContractDocuments $documents,
    ) {}

    /** @param  list<UploadedFile>  $photos */
    public function handle(
        Employee $employee,
        EmploymentType $type,
        string $startsOn,
        ?string $endsOn,
        ?string $notes,
        ?string $salary,
        array $photos,
    ): Contract {
        $stored = [];

        try {
            return DB::transaction(function () use ($employee, $type, $startsOn, $endsOn, $notes, $salary, $photos, &$stored): Contract {
                $contract = $this->create->handle($employee, $type, $startsOn, $endsOn, $notes, null, $salary);

                foreach ($photos as $index => $photo) {
                    $path = $this->files->store($photo, "contracts/{$employee->id}");
                    $stored[] = $path;

                    $contract->photos()->create([
                        'position' => $index + 1,
                        'file_path' => $path,
                        'file_original_name' => mb_substr($photo->getClientOriginalName(), 0, 255),
                    ]);
                    $this->documents->file($contract, $path, $photo->getClientOriginalName(), $index + 1); // V50
                }

                return $contract;
            });
        } catch (Throwable $e) {
            foreach ($stored as $path) {
                $this->files->delete($path);
            }

            throw $e;
        }
    }
}
