<?php

declare(strict_types=1);

namespace Modules\Requests\Models;

use Database\Factories\FaultReportStatusChangeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Identity\Models\User;
use Modules\Requests\Enums\FaultStatus;

/**
 * One status change of a fault report (history). from_status is null for the initial "open" entry.
 *
 * @property string $id
 * @property string $fault_report_id
 * @property FaultStatus|null $from_status
 * @property FaultStatus $to_status
 * @property string|null $note
 * @property string|null $changed_by_user_id
 * @property Carbon $occurred_at
 * @property-read User|null $changedBy
 */
#[Fillable(['fault_report_id', 'from_status', 'to_status', 'note', 'changed_by_user_id', 'occurred_at'])]
#[UseFactory(FaultReportStatusChangeFactory::class)]
final class FaultReportStatusChange extends Model
{
    /** @use HasFactory<FaultReportStatusChangeFactory> */
    use HasFactory;

    use HasUuids;

    public $timestamps = false;

    /** @return BelongsTo<FaultReport, $this> */
    public function faultReport(): BelongsTo
    {
        return $this->belongsTo(FaultReport::class);
    }

    /** @return BelongsTo<User, $this> */
    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by_user_id');
    }

    protected function casts(): array
    {
        return [
            'from_status' => FaultStatus::class,
            'to_status' => FaultStatus::class,
            'occurred_at' => 'datetime',
        ];
    }
}
