<?php

declare(strict_types=1);

namespace Modules\Custody\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Custody\Enums\ImportDisputeAction;

/**
 * One disputed custody record of a dispute; `action` is set when the dispute is upheld (null when rejected, or when
 * the record was already closed by then).
 *
 * @property string $id
 * @property string $dispute_id
 * @property string $custody_record_id
 * @property ImportDisputeAction|null $action
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read CustodyImportDispute $dispute
 * @property-read CustodyRecord $record
 */
#[Fillable(['dispute_id', 'custody_record_id', 'action'])]
final class CustodyImportDisputeLine extends Model
{
    use HasUuids;

    /** @return BelongsTo<CustodyImportDispute, $this> */
    public function dispute(): BelongsTo
    {
        return $this->belongsTo(CustodyImportDispute::class, 'dispute_id');
    }

    /** @return BelongsTo<CustodyRecord, $this> */
    public function record(): BelongsTo
    {
        return $this->belongsTo(CustodyRecord::class, 'custody_record_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['action' => ImportDisputeAction::class];
    }
}
