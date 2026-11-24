<?php

declare(strict_types=1);

namespace Modules\Employees\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Employees\Actions\DecideTerminationRequest;
use Modules\Employees\Enums\TerminationRequestStatus;
use Modules\Employees\Models\EmployeeTerminationRequest;
use Modules\Employees\Policies\TerminationRequestAccess;
use Modules\Employees\Services\CaseSalary;
use Modules\Identity\Models\User;
use Modules\Shared\Http\Resources\LoadsSummaries;
use Modules\Shared\Support\Summaries;

/** @mixin EmployeeTerminationRequest */
final class TerminationRequestResource extends JsonResource
{
    use LoadsSummaries;

    /** @return list<string> */
    protected static function summaryRelations(): array
    {
        return ['decidedBy.employee'];
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $this->loadSummaries();

        /** @var EmployeeTerminationRequest $termination */
        $termination = $this->resource;
        $viewer = $request->user();
        $pending = $termination->status === TerminationRequestStatus::Pending;
        $visible = $viewer instanceof User && TerminationRequestAccess::maySee($viewer, $termination);
        $decider = $visible && $pending && DecideTerminationRequest::mayDecide($viewer, $termination);

        return [
            'id' => $termination->id,
            /**
             * F3: what the viewer may do now (same rules as the endpoints).
             *
             * @var array{approve: bool, reject: bool, cancel: bool}
             */
            'abilities' => [
                'approve' => $decider,
                'reject' => $decider,
                'cancel' => $visible && $pending && $termination->requested_by_user_id === $viewer->id,
            ],
            'employee' => [
                'id' => $termination->employee->id,
                'employee_number' => $termination->employee->employee_number,
                'name' => $termination->employee->translatedName(),
            ],
            'terminated_at' => $termination->terminated_at->toDateString(),
            'termination_reason' => $termination->termination_reason,
            /** pending | approved | rejected | cancelled */
            'status' => $termination->status->value,
            'requested_by' => ['id' => $termination->requestedBy->id, 'name' => $termination->requestedBy->name],
            'decided_by_user_id' => $termination->decided_by_user_id,
            /** Summary (display fields only; null when you may not open it). */
            'decided_by' => Summaries::user($this->resource->decidedBy, self::viewerOf($request)),
            'decided_at' => $termination->decided_at?->toIso8601String(),
            'decision_note' => $termination->decision_note,
            'created_at' => $termination->created_at?->toIso8601String(),
            /**
             * M-6: the employee's current salary (IQD string decimal, or null), only for this request's decider while it
             * is pending (each view audited). Absent for everyone else.
             *
             * @var string|null
             */
            'current_salary' => $this->when($decider, fn (): ?string => app(CaseSalary::class)->reveal($termination, $termination->employee_id, 'termination')),
        ];
    }
}
