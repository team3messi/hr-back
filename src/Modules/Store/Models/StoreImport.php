<?php

declare(strict_types=1);

namespace Modules\Store\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Modules\Identity\Models\User;
use Modules\Store\Enums\StoreImportStatus;
use Modules\Store\Enums\StoreImportTemplate;
use Modules\Store\Policies\StoreImportPolicy;

/**
 * An uploaded store workbook and its preview (docs/STORE_IMPORT_PLAN.md). Seen, chosen and confirmed by its uploader
 * only (StoreImportAccess). The file lives on the private disk until the apply or the expiry sweep.
 *
 * @property string $id
 * @property string $uploaded_by_user_id
 * @property string $file_name
 * @property string|null $file_path
 * @property int $file_size
 * @property bool $update_details
 * @property StoreImportTemplate $template store | rooms
 * @property StoreImportStatus $status
 * @property array<string, array<string, int>>|null $summary
 * @property string|null $failure
 * @property Carbon|null $preview_ready_at
 * @property Carbon|null $expires_at
 * @property Carbon|null $applied_at
 * @property Carbon $created_at
 * @property-read User $uploader
 */
#[Fillable(['uploaded_by_user_id', 'template', 'file_name', 'file_path', 'file_size', 'update_details', 'status', 'summary', 'failure',
    'preview_ready_at', 'expires_at', 'applied_at'])]
#[UsePolicy(StoreImportPolicy::class)]
final class StoreImport extends Model
{
    use HasUuids;

    /** A ready preview may be confirmed for this long (§3 step 4). */
    public const int PREVIEW_MINUTES = 30;

    /** Above this many rows the preview (and the apply) run as a queued job (D9). */
    public const int QUEUE_ABOVE_ROWS = 1000;

    public function isRooms(): bool
    {
        return $this->template === StoreImportTemplate::Rooms;
    }

    /** True when the preview is ready but older than PREVIEW_MINUTES (or already swept). */
    public function isExpired(): bool
    {
        return $this->status === StoreImportStatus::Expired
            || ($this->status === StoreImportStatus::PreviewReady && $this->expires_at !== null && $this->expires_at->isPast());
    }

    /** @return BelongsTo<User, $this> */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_user_id');
    }

    /** @return HasMany<StoreImportRow, $this> */
    public function rows(): HasMany
    {
        return $this->hasMany(StoreImportRow::class, 'store_import_id');
    }

    protected function casts(): array
    {
        return [
            'file_size' => 'integer',
            'update_details' => 'boolean',
            'template' => StoreImportTemplate::class,
            'status' => StoreImportStatus::class,
            'summary' => 'array',
            'preview_ready_at' => 'datetime',
            'expires_at' => 'datetime',
            'applied_at' => 'datetime',
        ];
    }
}
