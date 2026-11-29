<?php

declare(strict_types=1);

namespace Modules\Custody\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * V49: the Excel / Word / PDF file an inventory count was filled from (kept as evidence).
 *
 * @property string $id
 * @property string $inventory_count_id
 * @property string|null $uploaded_by_user_id
 * @property string $file_name
 * @property string $file_path
 * @property string $format xlsx | docx | pdf
 * @property int $file_size
 * @property int $rows_read
 * @property int $rows_matched
 * @property Carbon $created_at
 */
#[Fillable(['inventory_count_id', 'uploaded_by_user_id', 'file_name', 'file_path', 'format', 'file_size', 'rows_read', 'rows_matched'])]
final class InventoryCountFile extends Model
{
    use HasUuids;

    /** @return BelongsTo<InventoryCount, $this> */
    public function count(): BelongsTo
    {
        return $this->belongsTo(InventoryCount::class, 'inventory_count_id');
    }
}
