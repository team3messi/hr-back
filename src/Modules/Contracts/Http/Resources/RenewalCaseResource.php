<?php

declare(strict_types=1);

namespace Modules\Contracts\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Contracts\Actions\ProcessContractRenewals;
use Modules\Contracts\Models\ContractRenewalCase;
use Modules\Contracts\Services\RenewalAbilities;
use Modules\Identity\Models\User;
use Modules\Workflow\Http\Resources\EmployeeSummaryResource;

/** @mixin ContractRenewalCase */
final class RenewalCaseResource extends JsonResource
{
    /** M-6 / RN-1: set only by `show` for the waiting decider and for an HR preparer with view_financial (audited there). */
    private bool $showSalary = false;

    private ?string $salary = null;

    /** M-6: set by `show` / `recommend` for HR and for the decider while the case awaits their decision. */
    private bool $showProposedSalary = false;

    public function withProposedSalary(): self
    {
        $this->showProposedSalary = true;

        return $this;
    }

    public function withSalary(?string $salary): self
    {
        $this->showSalary = true;
        $this->salary = $salary;

        return $this;
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            /** F3: recommend, decide, inform (POST contract-renewals/{id}/…): true ⇔ 2xx now. */
            'abilities' => RenewalAbilities::for($request->user() instanceof User ? $request->user() : null, $this->resource),
            'contract_id' => $this->contract_id,
            'employee' => $this->whenLoaded('employee', fn () => new EmployeeSummaryResource($this->employee)),
            /** Y-m-d: the contract's end date. */
            'ends_on' => $this->ends_on->toDateString(),
            'alerted_at' => $this->alerted_at->toIso8601String(),
            /** Y-m-d: Administration decides by this date (alert + 5 working days). */
            'decision_due_on' => $this->decision_due_on->toDateString(),
            /** awaiting_recommendation | awaiting_decision | decided | informed | cancelled */
            'status' => $this->status,
            'hr_recommendation' => $this->hr_recommendation,
            'hr_notes' => $this->hr_notes,
            /**
             * M-6: HR's proposed salary (IQD string decimal, or null), only on the case itself for HR and for the decider
             * while it awaits their decision. Absent in lists and for everyone else.
             *
             * @var string|null
             */
            'proposed_salary' => $this->when($this->showProposedSalary, fn (): ?string => $this->proposed_salary),
            'recommended_at' => $this->recommended_at?->toIso8601String(),
            'decision' => $this->decision,
            'decision_note' => $this->decision_note,
            'decided_at' => $this->decided_at?->toIso8601String(),
            /** Y-m-d: HR informs the employee by this date (decision + N working days, V13); null before the decision. */
            'inform_due_on' => $this->decided_at === null ? null : app(ProcessContractRenewals::class)->informDueOn($this->resource)->toDateString(),
            'informed_at' => $this->informed_at?->toIso8601String(),
            'informed_note' => $this->informed_note,
            'new_contract_id' => $this->new_contract_id,
            /** The archived renewal / non-renewal letter (employee document), if generated. */
            'letter_document_id' => $this->letter_document_id,
            /**
             * M-6: the employee's current salary (IQD string decimal, or null), ONLY on `GET contract-renewals/{id}` for
             * the case's decider while it awaits their decision and (RN-1) for an HR preparer with
             * `employees.view_financial`, never on its own case; each view audited. Absent everywhere else.
             *
             * @var string|null
             */
            'current_salary' => $this->when($this->showSalary, fn (): ?string => $this->salary),
        ];
    }
}
