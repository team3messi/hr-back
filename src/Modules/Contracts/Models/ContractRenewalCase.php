<?php

declare(strict_types=1);

namespace Modules\Contracts\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Contracts\Enums\RenewalStatus;
use Modules\Employees\Models\Contract;
use Modules\Employees\Models\Employee;
use Modules\Shared\Concerns\Auditable;

/**
 * A contract-renewal case (§14, decisions #2–#5): opened 30 days before the contract ends; HR recommends;
 * Administration decides within 5 working days of the alert; HR informs the employee. Department managers are not
 * involved.
 *
 * @property string $id
 * @property string $contract_id
 * @property string $employee_id
 * @property Carbon $ends_on
 * @property Carbon $alerted_at
 * @property Carbon $decision_due_on
 * @property RenewalStatus $status
 * @property string|null $hr_recommendation renew | not_renew
 * @property string|null $hr_notes
 * @property string|null $proposed_salary M-6: HR's proposed salary (IQD string decimal); protected like the salary
 * @property string|null $recommended_by_user_id
 * @property Carbon|null $recommended_at
 * @property string|null $decision renew | not_renew
 * @property string|null $decision_note
 * @property string|null $decided_by_user_id
 * @property Carbon|null $decided_at
 * @property Carbon|null $informed_at
 * @property string|null $informed_by_user_id
 * @property string|null $informed_note
 * @property string|null $new_contract_id
 * @property string|null $letter_document_id
 * @property Carbon|null $last_reminded_on
 * @property-read Contract $contract
 * @property-read Employee $employee
 */
#[Fillable([
    'contract_id', 'employee_id', 'ends_on', 'alerted_at', 'decision_due_on', 'status', 'hr_recommendation', 'hr_notes', 'proposed_salary',
    'recommended_by_user_id', 'recommended_at', 'decision', 'decision_note', 'decided_by_user_id', 'decided_at',
    'informed_at', 'informed_by_user_id', 'informed_note', 'new_contract_id', 'letter_document_id', 'last_reminded_on',
])]
final class ContractRenewalCase extends Model
{
    use Auditable;
    use HasUuids;

    /** @return BelongsTo<Contract, $this> */
    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class)->withTrashed();
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    /**
     * The audit log keeps who decided what and when (status, recommendation, decision, ids, dates), never the
     * free-text notes, which may be private.
     *
     * @return list<string>
     */
    public function auditExcluded(): array
    {
        return ['hr_notes', 'decision_note', 'informed_note'];
    }

    protected function casts(): array
    {
        return [
            'ends_on' => 'date',
            'alerted_at' => 'datetime',
            'decision_due_on' => 'date',
            'status' => RenewalStatus::class,
            'recommended_at' => 'datetime',
            'decided_at' => 'datetime',
            'informed_at' => 'datetime',
            'last_reminded_on' => 'date',
            'proposed_salary' => 'decimal:2',
        ];
    }
}
