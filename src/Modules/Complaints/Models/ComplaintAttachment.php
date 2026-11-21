<?php

declare(strict_types=1);

namespace Modules\Complaints\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Complaints\Casts\ComplaintEncrypted;
use Modules\Complaints\Enums\MessageAudience;
use Modules\Identity\Models\User;

/**
 * A file attached to a complaint (or one of its messages). The file is encrypted on disk; the original name too.
 * Shared = complainant + handlers; internal = handlers only. Downloads: 5-minute signed links, re-checked against
 * ComplaintVisibility, logged in complaint_access_logs. Append-only.
 *
 * @property string $id
 * @property string $complaint_id
 * @property string|null $message_id
 * @property string $uploaded_by_user_id
 * @property MessageAudience $audience
 * @property string $original_name
 * @property string $path
 * @property string $mime_type
 * @property int $size
 * @property Carbon $created_at
 * @property-read User|null $uploadedBy
 */
#[Fillable(['complaint_id', 'message_id', 'uploaded_by_user_id', 'audience', 'original_name', 'path', 'mime_type', 'size', 'created_at'])]
#[Hidden(['path', 'original_name'])]
final class ComplaintAttachment extends Model
{
    use HasUuids;

    public const ?string UPDATED_AT = null;

    /** @return BelongsTo<Complaint, $this> */
    public function complaint(): BelongsTo
    {
        return $this->belongsTo(Complaint::class);
    }

    /** @return BelongsTo<ComplaintMessage, $this> */
    public function message(): BelongsTo
    {
        return $this->belongsTo(ComplaintMessage::class, 'message_id');
    }

    /** @return BelongsTo<User, $this> */
    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_user_id');
    }

    protected function casts(): array
    {
        return [
            'audience' => MessageAudience::class,
            'original_name' => ComplaintEncrypted::class, // H-22
            'size' => 'integer',
        ];
    }
}
