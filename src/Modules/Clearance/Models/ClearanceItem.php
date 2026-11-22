<?php

declare(strict_types=1);

namespace Modules\Clearance\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Clearance\Enums\ClearanceItemKind;
use Modules\Clearance\Enums\ClearanceItemStatus;

/**
 * One checklist line of a clearance: an obligation of the former employee (custody, a cancelled request, a manual item).
 *
 * @property string $id
 * @property string $clearance_id
 * @property ClearanceItemKind $kind
 * @property string|null $title
 * @property string|null $subject_type
 * @property string|null $subject_id
 * @property ClearanceItemStatus $status
 * @property string|null $resolved_by_user_id
 * @property Carbon|null $resolved_at
 * @property string|null $note
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Clearance $clearance
 */
#[Fillable(['clearance_id', 'kind', 'title', 'subject_type', 'subject_id', 'status', 'resolved_by_user_id', 'resolved_at', 'note'])]
final class ClearanceItem extends Model
{
    use HasUuids;

    /** @return BelongsTo<Clearance, $this> */
    public function clearance(): BelongsTo
    {
        return $this->belongsTo(Clearance::class);
    }

    protected function casts(): array
    {
        return [
            'kind' => ClearanceItemKind::class,
            'status' => ClearanceItemStatus::class,
            'resolved_at' => 'datetime',
        ];
    }
}
