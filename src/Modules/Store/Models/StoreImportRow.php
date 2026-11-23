<?php

declare(strict_types=1);

namespace Modules\Store\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Store\Enums\StoreImportRowStatus;

/**
 * One parsed workbook row and its preview result. `data` holds the cell VALUES by field (never a formula; a formula
 * without a cached value is listed in data._formula), `messages` the codes + params (translated when shown),
 * `candidates` the employees offered for a manual choice ({id, employee_number, name} only), `choice` the uploader's
 * choice ({employee_id} | {department_id} | {accept_suggestion: true} | {skip: true}).
 *
 * @property string $id
 * @property string $store_import_id
 * @property string $sheet store template: items | handovers (StoreImportSheet); rooms template: the 1-based sheet index
 * @property int $row
 * @property StoreImportRowStatus $status
 * @property array<string, mixed> $data
 * @property list<array{code: string, params: array<string, string|int>}>|null $messages
 * @property list<array{id: string, employee_number: string, name: string}>|null $candidates
 * @property array<string, mixed>|null $choice
 * @property-read StoreImport $import
 */
#[Fillable(['store_import_id', 'sheet', 'row', 'status', 'data', 'messages', 'candidates', 'choice'])]
final class StoreImportRow extends Model
{
    use HasUuids;

    /** @return BelongsTo<StoreImport, $this> */
    public function import(): BelongsTo
    {
        return $this->belongsTo(StoreImport::class, 'store_import_id');
    }

    protected function casts(): array
    {
        return [
            'row' => 'integer',
            'status' => StoreImportRowStatus::class,
            'data' => 'array',
            'messages' => 'array',
            'candidates' => 'array',
            'choice' => 'array',
        ];
    }
}
