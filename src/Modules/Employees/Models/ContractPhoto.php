<?php

declare(strict_types=1);

namespace Modules\Employees\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Shared\Concerns\Auditable;

/**
 * One photo / scanned page of a contract, on the private disk. Kept with the contract, never deleted.
 *
 * @property string $id
 * @property string $contract_id
 * @property int $position 1-based, the order it was uploaded in
 * @property string $file_path
 * @property string $file_original_name
 */
#[Fillable(['contract_id', 'position', 'file_path', 'file_original_name'])]
final class ContractPhoto extends Model
{
    use Auditable;
    use HasUuids;

    /** @return BelongsTo<Contract, $this> */
    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class);
    }

    /** @return list<string> */
    public function auditExcluded(): array
    {
        return ['file_path'];
    }

    protected function casts(): array
    {
        return ['position' => 'integer'];
    }
}
