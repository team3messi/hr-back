<?php

declare(strict_types=1);

namespace Modules\HrImports\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\HrImports\Enums\HrImportChoice;
use Modules\HrImports\Enums\HrImportRowStatus;

/**
 * One parsed workbook row and its preview result. `data` holds the cell VALUES by field (never a formula; a formula
 * without a cached value is listed in `_formula`); `messages` [{code, params, message}]; `conflict` {type, …} for a row
 * that needs the uploader's choice; `choice` skip | update.
 *
 * @property string $id
 * @property string $hr_import_id
 * @property int $row
 * @property HrImportRowStatus $status
 * @property array<string, mixed> $data
 * @property list<array{code: string, params: array<string, string|int>, message: string}>|null $messages
 * @property array<string, mixed>|null $conflict
 * @property HrImportChoice|null $choice
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read HrImport $import
 */
#[Fillable(['hr_import_id', 'row', 'status', 'data', 'messages', 'conflict', 'choice'])]
final class HrImportRow extends Model
{
    use HasUuids;

    /** @return BelongsTo<HrImport, $this> */
    public function import(): BelongsTo
    {
        return $this->belongsTo(HrImport::class, 'hr_import_id');
    }

    protected function casts(): array
    {
        return [
            'row' => 'integer',
            'status' => HrImportRowStatus::class,
            'data' => 'array',
            'messages' => 'array',
            'conflict' => 'array',
            'choice' => HrImportChoice::class,
        ];
    }
}
