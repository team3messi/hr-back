<?php

declare(strict_types=1);

namespace Modules\Clearance\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An issued clearance certificate, archived as an employee document. Kept as history: a later certificate of the same
 * clearance supersedes it (Q-CL3).
 *
 * @property string $id
 * @property string $clearance_id
 * @property string $document_id
 * @property Carbon $issued_at
 * @property string|null $issued_by_user_id
 * @property string|null $supersedes_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['clearance_id', 'document_id', 'issued_at', 'issued_by_user_id', 'supersedes_id'])]
final class ClearanceCertificate extends Model
{
    use HasUuids;

    /** @return BelongsTo<Clearance, $this> */
    public function clearance(): BelongsTo
    {
        return $this->belongsTo(Clearance::class);
    }

    protected function casts(): array
    {
        return ['issued_at' => 'datetime'];
    }
}
