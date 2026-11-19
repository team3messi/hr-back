<?php

declare(strict_types=1);

namespace Modules\Attendance\Models;

use Database\Factories\FingerprintCorrectionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Attendance\Enums\CorrectionStatus;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;

/**
 * A fingerprint-correction request (T7). Becomes an Approvable on the workflow engine (worker 3).
 *
 * @property string $id
 * @property string $employee_id
 * @property Carbon $date
 * @property string|null $requested_in
 * @property string|null $requested_out
 * @property bool $requested_out_next_day
 * @property string $reason
 * @property CorrectionStatus $status
 * @property string|null $submitted_by_user_id
 */
#[Fillable(['employee_id', 'date', 'requested_in', 'requested_out', 'requested_out_next_day', 'reason', 'status', 'submitted_by_user_id'])]
#[UseFactory(FingerprintCorrectionFactory::class)]
final class FingerprintCorrection extends Model
{
    /** @use HasFactory<FingerprintCorrectionFactory> */
    use HasFactory;

    use HasUuids;

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** @return BelongsTo<User, $this> */
    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by_user_id');
    }

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'requested_out_next_day' => 'boolean',
            'status' => CorrectionStatus::class,
        ];
    }
}
