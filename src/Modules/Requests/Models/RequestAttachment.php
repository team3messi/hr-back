<?php

declare(strict_types=1);

namespace Modules\Requests\Models;

use Database\Factories\RequestAttachmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Modules\Documents\Models\EmployeeDocument;
use Modules\Identity\Models\User;
use Modules\Shared\Concerns\Auditable;

/**
 * A file attached to a request (fault report photo, medical report, ...), stored on the private disk.
 * `restricted` files (D6/E5, e.g. medical reports) can be opened only by the requester, HR and
 * Administration, never by department managers.
 *
 * @property string $id
 * @property string $attachable_type
 * @property string $attachable_id
 * @property string $file_path
 * @property string $original_name
 * @property string $mime_type
 * @property int $size_bytes
 * @property bool $restricted
 * @property string|null $uploaded_by_user_id
 * @property string|null $employee_document_id set once copied into the employee's documents (D5)
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read Model|null $attachable
 */
#[Fillable(['file_path', 'original_name', 'mime_type', 'size_bytes', 'restricted', 'uploaded_by_user_id', 'employee_document_id'])]
#[UseFactory(RequestAttachmentFactory::class)]
final class RequestAttachment extends Model
{
    use Auditable;

    /** @use HasFactory<RequestAttachmentFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    /** @return MorphTo<Model, $this> */
    public function attachable(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return BelongsTo<User, $this> */
    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_user_id');
    }

    /** @return BelongsTo<EmployeeDocument, $this> */
    public function employeeDocument(): BelongsTo
    {
        return $this->belongsTo(EmployeeDocument::class);
    }

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'restricted' => 'boolean',
        ];
    }
}
