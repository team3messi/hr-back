<?php

declare(strict_types=1);

namespace Modules\Letters\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Letters\Enums\WarningDecision;
use Modules\Letters\Enums\WarningLevel;
use Modules\Letters\Enums\WarningSource;
use Modules\Letters\Enums\WarningStatus;
use Modules\Letters\Policies\LetterAccess;
use Modules\Requests\Contracts\HasAttachments;
use Modules\Requests\Models\RequestAttachment;
use Modules\Shared\Concerns\Auditable;

/**
 * One warning case (G4, L2): a manager's documented recommendation or HR's own record → the employee may respond
 * within 3 working days → HR proposes a level → the Deputy CEO approves or rejects → HR informs the employee and
 * archives the letter (a document type hidden from managers). Never issued on a manager's proposal alone.
 *
 * @property string $id
 * @property string|null $number
 * @property string $employee_id
 * @property WarningSource $source
 * @property string|null $recommended_by_employee_id
 * @property string|null $created_by_user_id
 * @property Carbon $incident_date
 * @property string $description
 * @property WarningStatus $status
 * @property string|null $recorded_by_user_id
 * @property Carbon|null $recorded_at
 * @property Carbon|null $response_due_on
 * @property string|null $employee_response
 * @property Carbon|null $responded_at
 * @property WarningLevel|null $proposed_level
 * @property string|null $proposal_text
 * @property string|null $proposed_by_user_id
 * @property Carbon|null $proposed_at
 * @property WarningDecision|null $decision
 * @property string|null $decision_note
 * @property string|null $decided_by_user_id
 * @property Carbon|null $decided_at
 * @property string|null $body
 * @property Carbon|null $informed_at
 * @property string|null $informed_by_user_id
 * @property string|null $employee_document_id
 * @property string|null $dismissed_by_user_id
 * @property Carbon|null $dismissed_at
 * @property string|null $dismiss_reason
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Employee $employee
 */
#[Fillable([
    'number', 'employee_id', 'source', 'recommended_by_employee_id', 'created_by_user_id', 'incident_date', 'description',
    'status', 'recorded_by_user_id', 'recorded_at', 'response_due_on', 'employee_response', 'responded_at',
    'proposed_level', 'proposal_text', 'proposed_by_user_id', 'proposed_at', 'decision', 'decision_note',
    'decided_by_user_id', 'decided_at', 'body', 'informed_at', 'informed_by_user_id', 'employee_document_id',
    'dismissed_by_user_id', 'dismissed_at', 'dismiss_reason',
])]
final class Warning extends Model implements HasAttachments
{
    use Auditable;
    use HasUuids;

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    /** @return BelongsTo<Employee, $this> */
    public function recommendedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'recommended_by_employee_id')->withTrashed();
    }

    /** @return MorphMany<RequestAttachment, $this> */
    public function attachments(): MorphMany
    {
        return $this->morphMany(RequestAttachment::class, 'attachable');
    }

    public function attachmentOwner(): Employee
    {
        return $this->employee;
    }

    /** Attachments (evidence, the response, the signed copy) are for HR and the Deputy CEO only, never the subject. */
    public function attachmentsVisibleTo(User $user): bool
    {
        return app(LetterAccess::class)->warningFull($user, $this);
    }

    /** @return list<string> */
    public function auditExcluded(): array
    {
        return ['description', 'employee_response', 'proposal_text', 'decision_note', 'body', 'dismiss_reason'];
    }

    /** @return BelongsTo<User, $this> */
    public function dismissedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dismissed_by_user_id');
    }

    protected function casts(): array
    {
        return [
            'source' => WarningSource::class,
            'status' => WarningStatus::class,
            'proposed_level' => WarningLevel::class,
            'decision' => WarningDecision::class,
            'incident_date' => 'date',
            'recorded_at' => 'datetime',
            'response_due_on' => 'date',
            'responded_at' => 'datetime',
            'proposed_at' => 'datetime',
            'decided_at' => 'datetime',
            'informed_at' => 'datetime',
            'dismissed_at' => 'datetime',
        ];
    }
}
