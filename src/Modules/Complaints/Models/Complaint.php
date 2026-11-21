<?php

declare(strict_types=1);

namespace Modules\Complaints\Models;

use Database\Factories\ComplaintFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Modules\Complaints\Casts\ComplaintEncrypted;
use Modules\Complaints\Enums\ComplaintChannel;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Enums\ComplaintStatus;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;

/**
 * A complaint (Phase 5). NOT Auditable: complaint data never goes to audit_logs (readable by HR and
 * system_admin); every access goes to complaint_access_logs. Subject, description and closing note are encrypted.
 * Visibility: ONLY through Contracts\ComplaintVisibility.
 *
 * @property string $id
 * @property string $number
 * @property string $complainant_employee_id
 * @property string|null $submitted_by_user_id
 * @property string|null $routing_department_id
 * @property string|null $routing_manager_employee_id the department manager frozen at filing (G-07 / G-40); null = none or legacy
 * @property ComplaintLevel $level
 * @property ComplaintLevel $minimum_level
 * @property ComplaintChannel $channel
 * @property ComplaintStatus $status
 * @property string $subject
 * @property string $description
 * @property string|null $related_complaint_id
 * @property string|null $handler_user_id
 * @property Carbon $submitted_at
 * @property Carbon|null $due_at
 * @property Carbon|null $escalated_at
 * @property string|null $escalated_to_user_id
 * @property Carbon|null $reminded_at
 * @property Carbon|null $closed_at
 * @property string|null $closed_by_user_id
 * @property string|null $closing_note
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Employee $complainant
 * @property-read Department|null $routingDepartment
 * @property-read User|null $handler
 * @property-read Collection<int, ComplaintParty> $parties
 * @property-read Collection<int, ComplaintLevelChange> $levelChanges
 * @property-read Collection<int, ComplaintDisclosure> $disclosures
 */
#[Fillable([
    'number', 'complainant_employee_id', 'submitted_by_user_id', 'routing_department_id', 'routing_manager_employee_id', 'level', 'minimum_level',
    'channel', 'status', 'subject', 'description', 'related_complaint_id', 'handler_user_id', 'submitted_at', 'due_at',
    'escalated_at', 'escalated_to_user_id', 'reminded_at', 'closed_at', 'closed_by_user_id', 'closing_note',
])]
#[Hidden(['subject', 'description', 'closing_note'])]
#[UseFactory(ComplaintFactory::class)]
final class Complaint extends Model
{
    /** @use HasFactory<ComplaintFactory> */
    use HasFactory;

    use HasUuids;

    /** @return BelongsTo<Employee, $this> */
    public function complainant(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'complainant_employee_id')->withTrashed();
    }

    /** @return BelongsTo<Department, $this> */
    public function routingDepartment(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'routing_department_id');
    }

    /** @return BelongsTo<User, $this> */
    public function handler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handler_user_id');
    }

    /** @return BelongsTo<self, $this> */
    public function relatedComplaint(): BelongsTo
    {
        return $this->belongsTo(self::class, 'related_complaint_id');
    }

    /** @return HasMany<ComplaintParty, $this> */
    public function parties(): HasMany
    {
        return $this->hasMany(ComplaintParty::class);
    }

    /** @return HasMany<ComplaintLevelChange, $this> */
    public function levelChanges(): HasMany
    {
        return $this->hasMany(ComplaintLevelChange::class)->orderBy('occurred_at')->orderBy('id');
    }

    /** @return HasMany<ComplaintAssignment, $this> */
    public function assignments(): HasMany
    {
        return $this->hasMany(ComplaintAssignment::class)->orderBy('started_at')->orderBy('id');
    }

    /** @return HasMany<ComplaintDisclosure, $this> */
    public function disclosures(): HasMany
    {
        return $this->hasMany(ComplaintDisclosure::class);
    }

    /** @return HasMany<ComplaintMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(ComplaintMessage::class)->orderBy('created_at')->orderBy('id');
    }

    /** @return HasMany<ComplaintAttachment, $this> */
    public function attachments(): HasMany
    {
        return $this->hasMany(ComplaintAttachment::class)->orderBy('created_at')->orderBy('id');
    }

    /** @return HasMany<ComplaintAccessLog, $this> */
    public function accessLogs(): HasMany
    {
        return $this->hasMany(ComplaintAccessLog::class)->orderBy('occurred_at')->orderBy('id');
    }

    public function isClosed(): bool
    {
        return $this->status === ComplaintStatus::Closed;
    }

    public function isOverdue(): bool
    {
        return ! $this->isClosed() && $this->due_at !== null && $this->due_at->isPast();
    }

    protected function casts(): array
    {
        return [
            'level' => ComplaintLevel::class,
            'minimum_level' => ComplaintLevel::class,
            'channel' => ComplaintChannel::class,
            'status' => ComplaintStatus::class,
            // H-22: the dedicated complaints key, never APP_KEY.
            'subject' => ComplaintEncrypted::class,
            'description' => ComplaintEncrypted::class,
            'closing_note' => ComplaintEncrypted::class,
            'submitted_at' => 'datetime',
            'due_at' => 'datetime',
            'escalated_at' => 'datetime',
            'reminded_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }
}
