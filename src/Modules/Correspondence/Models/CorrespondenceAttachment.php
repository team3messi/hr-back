<?php

declare(strict_types=1);

namespace Modules\Correspondence\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A file of a letter on the private disk (CO7), served only through a 5-minute signed link.
 *
 * @property string $id
 * @property string $correspondence_id
 * @property string $uploaded_by_user_id
 * @property string $path
 * @property string $original_name
 * @property string $mime
 * @property int $size
 * @property Carbon|null $created_at
 * @property-read Correspondence $correspondence
 */
#[Fillable(['correspondence_id', 'uploaded_by_user_id', 'path', 'original_name', 'mime', 'size'])]
final class CorrespondenceAttachment extends Model
{
    use HasUuids;

    /** @return BelongsTo<Correspondence, $this> */
    public function correspondence(): BelongsTo
    {
        return $this->belongsTo(Correspondence::class, 'correspondence_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['size' => 'integer'];
    }
}
