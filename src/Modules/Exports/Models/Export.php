<?php

declare(strict_types=1);

namespace Modules\Exports\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Exports\Enums\ExportFormat;
use Modules\Exports\Enums\ExportList;
use Modules\Exports\Enums\ExportStatus;
use Modules\Identity\Models\User;

/**
 * One requested export. The row never holds exported data: only the validated list filters, the outcome and the path of
 * the file on the private disk (deleted 24 h after it was built; the row is kept as `expired`).
 *
 * @property string $id
 * @property string $user_id
 * @property ExportList $list_key
 * @property ExportFormat $format
 * @property array<string, mixed> $filters
 * @property ExportStatus $status
 * @property int|null $row_count
 * @property string|null $file_path
 * @property int|null $file_size
 * @property string|null $error_code
 * @property CarbonImmutable|null $finished_at
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read User $user
 */
final class Export extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'list_key' => ExportList::class,
            'format' => ExportFormat::class,
            'filters' => 'array',
            'status' => ExportStatus::class,
            'row_count' => 'integer',
            'file_size' => 'integer',
            'finished_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The status as of now: a done export past its lifetime reads `expired` even before the cleanup job ran. */
    public function currentStatus(): ExportStatus
    {
        if ($this->status === ExportStatus::Done && $this->expires_at !== null && ! $this->expires_at->isFuture()) {
            return ExportStatus::Expired;
        }

        return $this->status;
    }

    /** @return array<string, mixed> */
    public function filterValues(): array
    {
        return $this->filters;
    }
}
