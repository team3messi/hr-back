<?php

declare(strict_types=1);

namespace Modules\Contracts\Actions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Contracts\Enums\RenewalStatus;
use Modules\Contracts\Events\RenewalNotice;
use Modules\Contracts\Models\ContractRenewalCase;
use Modules\Contracts\Services\RenewalAccess;
use Modules\Documents\Models\DocumentType;
use Modules\Employees\Models\Contract;
use Modules\Identity\Models\User;
use Modules\Letters\Actions\ArchiveLetterToEmployeeFile;
use Modules\Letters\Contracts\LetterRenderer;
use Modules\Letters\Enums\LetterKind;
use Modules\Shared\Services\DocumentNumber;

/**
 * HR records that the employee was informed of the decision (decisions #4–#5): optional link to the new contract
 * (renew; HR records it with the existing endpoint), optional letter rendered from the active renewal / non-renewal
 * template, numbered CL-YYYY-NNNN and archived into the employee file (frozen PDF). The employee is notified.
 */
final readonly class InformRenewal
{
    public function __construct(
        private RenewalAccess $access,
        private LetterRenderer $letters,
        private ArchiveLetterToEmployeeFile $archive,
        private DocumentNumber $numbers,
    ) {}

    public function handle(ContractRenewalCase $case, User $hr, ?string $note, ?string $newContractId, bool $generateLetter): ContractRenewalCase
    {
        return DB::transaction(function () use ($case, $hr, $note, $newContractId, $generateLetter): ContractRenewalCase {
            $locked = ContractRenewalCase::query()->lockForUpdate()->findOrFail($case->id);

            if (! $this->access->canPrepare($hr, $locked)) {
                throw new AuthorizationException;
            }

            if ($locked->status !== RenewalStatus::Decided) {
                throw ValidationException::withMessages(['case' => __('contracts.not_decided')]);
            }

            $newContract = null;

            if ($newContractId !== null) {
                $newContract = Contract::query()->whereKey($newContractId)->where('employee_id', $locked->employee_id)
                    ->whereDate('starts_on', '>', $locked->contract->starts_on->toDateString())
                    ->first();

                if (! $newContract instanceof Contract || $locked->decision !== 'renew') {
                    throw ValidationException::withMessages(['new_contract_id' => __('contracts.new_contract_invalid')]);
                }
            }

            $locked->update([
                'informed_at' => now(),
                'informed_by_user_id' => $hr->id,
                'informed_note' => $note,
                'new_contract_id' => $newContract?->id,
                'status' => RenewalStatus::Informed,
            ]);

            // Last: the archived PDF is written to disk, so nothing after it may roll the transaction back.
            if ($generateLetter) {
                $locked->update(['letter_document_id' => $this->letter($locked, $hr, $note, $newContract)]);
            }

            RenewalNotice::dispatch($locked->id, 'informed');

            return $locked;
        });
    }

    private function letter(ContractRenewalCase $case, User $hr, ?string $note, ?Contract $newContract): string
    {
        $employee = $case->employee;
        $renew = $case->decision === 'renew';
        $kind = $renew ? LetterKind::ContractRenewal : LetterKind::ContractNonRenewal;

        $letter = $this->letters->render($kind, array_filter([
            'employee_name' => $employee->full_name_ar,
            'employee_number' => $employee->employee_number,
            'department' => $employee->department->name_ar,
            'job_title' => $employee->jobTitle->name_ar,
            'contract_end_date' => $case->ends_on->toDateString(),
            'new_end_date' => $renew ? $newContract?->ends_on?->toDateString() : null,
            'note' => $note,
        ], fn (?string $v): bool => $v !== null));

        $number = $this->numbers->next('contract_letter', 'CL');
        $typeId = DocumentType::query()->where('code', 'contract_letter')->value('id');

        if (! is_string($typeId)) {
            throw ValidationException::withMessages(['generate_letter' => __('contracts.letter_type_missing')]);
        }

        return $this->archive->handle($employee, $typeId, "{$letter->title} {$number}", $this->letters->pdf($letter, $number, now()), $hr)->id;
    }
}
