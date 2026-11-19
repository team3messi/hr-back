<?php

declare(strict_types=1);

namespace Modules\Documents\Models;

use Database\Factories\EmployeeDocumentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Shared\Concerns\Auditable;

/**
 * A file in an employee's record, stored on the private disk.
 *
 * @property string $id
 * @property string $employee_id
 * @property string $document_type_id
 * @property string|null $title
 * @property string $file_path
 * @property string $original_name
 * @property string $mime_type
 * @property int $size_bytes
 * @property Carbon|null $expires_on
 * @property string|null $uploaded_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read DocumentType $documentType
 * @property-read Employee|null $employee null when the employee is soft-deleted
 */
#[Fillable(['employee_id', 'document_type_id', 'title', 'file_path', 'original_name', 'mime_type', 'size_bytes', 'expires_on', 'uploaded_by_user_id'])]
#[UseFactory(EmployeeDocumentFactory::class)]
final class EmployeeDocument extends Model
{
    use Auditable;

    /** @use HasFactory<EmployeeDocumentFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** @return BelongsTo<DocumentType, $this> */
    public function documentType(): BelongsTo
    {
        return $this->belongsTo(DocumentType::class);
    }

    /** @return BelongsTo<User, $this> */
    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_user_id');
    }

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'expires_on' => 'date',
        ];
    }
}
