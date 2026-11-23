<?php

declare(strict_types=1);

namespace Modules\Training\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Employees\Models\Employee;
use Modules\Training\Enums\TrainingStatus;
use Modules\Training\Policies\TrainingPolicy;

/**
 * One training an employee attended (PHASE_11_PLAN §0.5 T1): submitted by the employee (or added by HR), verified by
 * HR. No course catalog and no cost (T6). The certificate stays on the private disk; on approval a copy becomes an
 * employee document of type training_certificate (certificate_document_id). Never deleted: rejected and withdrawn
 * records stay as history (T3).
 *
 * @property string $id
 * @property string $employee_id
 * @property string $course_name
 * @property string $provider
 * @property Carbon $starts_on
 * @property Carbon $ends_on
 * @property string $hours decimal(6,1)
 * @property TrainingStatus $status
 * @property string|null $rejection_reason
 * @property string|null $certificate_path
 * @property string|null $certificate_original_name
 * @property string|null $certificate_document_id
 * @property string $submitted_by_user_id
 * @property string|null $decided_by_user_id
 * @property Carbon|null $decided_at
 * @property Carbon $created_at
 * @property-read Employee $employee
 */
#[Fillable(['employee_id', 'course_name', 'provider', 'starts_on', 'ends_on', 'hours', 'status', 'rejection_reason', 'certificate_path',
    'certificate_original_name', 'certificate_document_id', 'submitted_by_user_id', 'decided_by_user_id', 'decided_at'])]
#[UsePolicy(TrainingPolicy::class)]
final class Training extends Model
{
    use HasUuids;

    public function isUnderReview(): bool
    {
        return $this->status === TrainingStatus::UnderReview;
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    protected function casts(): array
    {
        return [
            'starts_on' => 'date',
            'ends_on' => 'date',
            'hours' => 'decimal:1',
            'status' => TrainingStatus::class,
            'decided_at' => 'datetime',
        ];
    }
}
