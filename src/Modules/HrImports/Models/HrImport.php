<?php

declare(strict_types=1);

namespace Modules\HrImports\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Modules\HrImports\Enums\HrImportKind;
use Modules\HrImports\Enums\HrImportStatus;
use Modules\Identity\Models\User;

/**
 * An uploaded HR go-live workbook and its preview. Seen, chosen and confirmed by its uploader only (while holding
 * hr_imports.manage); the preview expires PREVIEW_MINUTES after it is ready.
 *
 * @property string $id
 * @property string $uploaded_by_user_id
 * @property HrImportKind $kind
 * @property Carbon|null $as_of
 * @property string $file_name
 * @property string|null $file_path
 * @property int $file_size
 * @property HrImportStatus $status
 * @property array<string, mixed>|null $summary
 * @property string|null $failure
 * @property Carbon|null $preview_ready_at
 * @property Carbon|null $expires_at
 * @property Carbon|null $applied_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $uploader
 * @property-read Collection<int, HrImportRow> $rows
 */
#[Fillable(['uploaded_by_user_id', 'kind', 'as_of', 'file_name', 'file_path', 'file_size', 'status', 'summary', 'failure',
    'preview_ready_at', 'expires_at', 'applied_at'])]
final class HrImport extends Model
{
    use HasUuids;

    public const int PREVIEW_MINUTES = 30;

    /** Above this many rows the preview is built by a queued job (as the store import). */
    public const int QUEUE_ABOVE_ROWS = 1000;

    /** True when the preview is ready but older than PREVIEW_MINUTES (or already swept). */
    public function isExpired(): bool
    {
        return $this->status === HrImportStatus::Expired
            || ($this->status === HrImportStatus::PreviewReady && $this->expires_at !== null && $this->expires_at->isPast());
    }

    /** @return BelongsTo<User, $this> */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_user_id');
    }

    /** @return HasMany<HrImportRow, $this> */
    public function rows(): HasMany
    {
        return $this->hasMany(HrImportRow::class)->orderBy('row');
    }

    protected function casts(): array
    {
        return [
            'kind' => HrImportKind::class,
            'status' => HrImportStatus::class,
            'as_of' => 'date',
            'summary' => 'array',
            'file_size' => 'integer',
            'preview_ready_at' => 'datetime',
            'expires_at' => 'datetime',
            'applied_at' => 'datetime',
        ];
    }
}
