<?php

declare(strict_types=1);

namespace Modules\Recruitment\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;
use Modules\Organization\Models\JobTitle;
use Modules\Recruitment\Enums\CandidateSource;
use Modules\Recruitment\Enums\CandidateStage;
use Modules\Recruitment\Enums\RejectionReason;

/**
 * A job candidate (PHASE_11_PLAN §0.5 R1–R9, §6): no system account; personal data (name, contacts, CV, rejection
 * note) is removed by the purge 6 months after a rejection, the anonymous record stays (R7). Read-only once converted
 * to an employee (R6) or purged. Audited through CandidateAudit only (Q3 b: field names, never personal values).
 *
 * @property string $id
 * @property string|null $full_name
 * @property string|null $phone
 * @property string|null $email
 * @property string|null $cv_path
 * @property string|null $cv_original_name
 * @property string|null $rejection_note
 * @property string $department_id the hiring department
 * @property string|null $job_title_id
 * @property CandidateSource $source
 * @property CandidateStage $stage
 * @property Carbon|null $stage_changed_at
 * @property Carbon|null $interview_at
 * @property RejectionReason|null $rejection_reason
 * @property string|null $converted_employee_id
 * @property Carbon|null $purge_after
 * @property Carbon|null $purged_at
 * @property string $created_by_user_id
 * @property Carbon $created_at
 * @property Carbon|null $updated_at
 * @property-read Department $department
 * @property-read JobTitle|null $jobTitle
 * @property-read Employee|null $convertedEmployee
 */
#[Fillable(['full_name', 'phone', 'email', 'cv_path', 'cv_original_name', 'rejection_note', 'department_id', 'job_title_id', 'source',
    'stage', 'stage_changed_at', 'interview_at', 'rejection_reason', 'converted_employee_id', 'purge_after', 'purged_at', 'created_by_user_id'])]
final class Candidate extends Model
{
    use HasUuids;

    /** Converted (R6) or purged (R7): nothing changes any more. */
    public function isReadOnly(): bool
    {
        return $this->converted_employee_id !== null || $this->purged_at !== null;
    }

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** @return BelongsTo<JobTitle, $this> */
    public function jobTitle(): BelongsTo
    {
        return $this->belongsTo(JobTitle::class);
    }

    /** @return BelongsTo<Employee, $this> */
    public function convertedEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'converted_employee_id');
    }

    /** @return HasMany<CandidateNote, $this> */
    public function notes(): HasMany
    {
        return $this->hasMany(CandidateNote::class)->orderBy('created_at')->orderBy('id');
    }

    /** @return HasMany<CandidateStageEvent, $this> */
    public function stageEvents(): HasMany
    {
        return $this->hasMany(CandidateStageEvent::class)->orderBy('occurred_at')->orderBy('id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'source' => CandidateSource::class,
            'stage' => CandidateStage::class,
            'rejection_reason' => RejectionReason::class,
            'stage_changed_at' => 'datetime',
            'interview_at' => 'datetime',
            'purge_after' => 'datetime',
            'purged_at' => 'datetime',
        ];
    }
}
