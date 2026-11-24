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
use Modules\Letters\Enums\ThankYouStatus;
use Modules\Letters\Policies\LetterAccess;
use Modules\Requests\Contracts\HasAttachments;
use Modules\Requests\Models\RequestAttachment;
use Modules\Shared\Concerns\Auditable;

/**
 * A thank-you letter (G3): drafted by HR or the CEO (V10); the CEO's approval issues it (TL- number, PDF
 * archived into the employee file, the employee notified and asked to acknowledge). body = the letter text (safe
 * HTML), frozen at issue.
 *
 * @property string $id
 * @property string|null $number
 * @property string $employee_id
 * @property string|null $template_id
 * @property string $subject
 * @property string $body
 * @property ThankYouStatus $status
 * @property string|null $drafted_by_user_id
 * @property string|null $approved_by_user_id
 * @property Carbon|null $issued_at
 * @property Carbon|null $acknowledged_at
 * @property string|null $acknowledged_by_user_id
 * @property string|null $employee_document_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Employee $employee
 */
#[Fillable([
    'number', 'employee_id', 'template_id', 'subject', 'body', 'status', 'drafted_by_user_id', 'approved_by_user_id',
    'issued_at', 'acknowledged_at', 'acknowledged_by_user_id', 'employee_document_id',
])]
final class ThankYouLetter extends Model implements HasAttachments
{
    use Auditable;
    use HasUuids;

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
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

    /** The signed copy: HR, the CEO and the employee (never the manager, who sees title + date only). */
    public function attachmentsVisibleTo(User $user): bool
    {
        return app(LetterAccess::class)->thankYouFull($user, $this);
    }

    /** @return list<string> */
    public function auditExcluded(): array
    {
        return ['body'];
    }

    /** @return BelongsTo<User, $this> */
    public function draftedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'drafted_by_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    protected function casts(): array
    {
        return [
            'status' => ThankYouStatus::class,
            'issued_at' => 'datetime',
            'acknowledged_at' => 'datetime',
        ];
    }
}
