<?php

declare(strict_types=1);

namespace Modules\Attendance\Models;

use Database\Factories\AttendanceImportBatchFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Identity\Models\User;

/**
 * One uploaded attendance file (T8 fallback): ZKTeco attlog or CSV.
 *
 * @property string $id
 * @property string $file_name
 * @property string $format
 * @property int $rows_total
 * @property int $rows_imported
 * @property int $rows_duplicate
 * @property int $rows_unmatched
 * @property int $rows_invalid
 * @property list<array{line: int, reason: string}>|null $invalid_lines
 * @property string|null $imported_by_user_id
 */
#[Fillable(['file_name', 'format', 'rows_total', 'rows_imported', 'rows_duplicate', 'rows_unmatched', 'rows_invalid', 'invalid_lines', 'imported_by_user_id'])]
#[UseFactory(AttendanceImportBatchFactory::class)]
final class AttendanceImportBatch extends Model
{
    /** @use HasFactory<AttendanceImportBatchFactory> */
    use HasFactory;

    use HasUuids;

    /** @return HasMany<AttendancePunch, $this> */
    public function punches(): HasMany
    {
        return $this->hasMany(AttendancePunch::class, 'import_batch_id');
    }

    /** @return BelongsTo<User, $this> */
    public function importedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'imported_by_user_id');
    }

    protected function casts(): array
    {
        return [
            'rows_total' => 'integer',
            'rows_imported' => 'integer',
            'rows_duplicate' => 'integer',
            'rows_unmatched' => 'integer',
            'rows_invalid' => 'integer',
            'invalid_lines' => 'array',
        ];
    }
}
