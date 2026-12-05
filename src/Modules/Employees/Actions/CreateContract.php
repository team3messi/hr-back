<?php

declare(strict_types=1);

namespace Modules\Employees\Actions;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Modules\Documents\Services\ContractDocuments;
use Modules\Employees\Enums\EmploymentType;
use Modules\Employees\Models\Contract;
use Modules\Employees\Models\Employee;
use Modules\Employees\Services\ContractRules;
use Modules\Employees\Services\PrivateFiles;
use Throwable;

final readonly class CreateContract
{
    public function __construct(
        private ContractRules $rules,
        private PrivateFiles $files,
        private ContractDocuments $documents,
    ) {}

    public function handle(
        Employee $employee,
        EmploymentType $type,
        string $startsOn,
        ?string $endsOn,
        ?string $notes,
        ?UploadedFile $file,
        ?string $salary = null,
    ): Contract {
        return DB::transaction(function () use ($employee, $type, $startsOn, $endsOn, $notes, $file, $salary): Contract {
            // Serialize contract writes per employee so two requests cannot create overlapping contracts.
            Employee::query()->whereKey($employee->id)->lockForUpdate()->first();

            $this->rules->assert(
                $employee->id,
                $type,
                Carbon::parse($startsOn),
                $endsOn === null ? null : Carbon::parse($endsOn),
            );

            $path = $file === null ? null : $this->files->store($file, "contracts/{$employee->id}");
            $actorId = Auth::id();

            try {
                $contract = Contract::query()->create([
                    'employee_id' => $employee->id,
                    'type' => $type,
                    'starts_on' => $startsOn,
                    'ends_on' => $endsOn,
                    'notes' => $notes,
                    'salary' => $salary,
                    'file_path' => $path,
                    'file_original_name' => $file?->getClientOriginalName(),
                    'created_by_user_id' => is_string($actorId) ? $actorId : null,
                ]);

                if ($path !== null) {
                    $this->documents->file($contract, $path, $file->getClientOriginalName()); // V50
                }

                return $contract;
            } catch (Throwable $e) {
                if ($path !== null) {
                    $this->files->delete($path);
                }

                throw $e;
            }
        });
    }
}
