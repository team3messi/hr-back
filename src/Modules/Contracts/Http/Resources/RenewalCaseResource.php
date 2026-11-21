<?php

declare(strict_types=1);

namespace Modules\Contracts\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Contracts\Actions\ProcessContractRenewals;
use Modules\Contracts\Models\ContractRenewalCase;
use Modules\Workflow\Http\Resources\EmployeeSummaryResource;

/** @mixin ContractRenewalCase */
final class RenewalCaseResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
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
        ];
    }
}
