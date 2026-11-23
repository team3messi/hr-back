<?php

declare(strict_types=1);

namespace Modules\Documents\Models;

use Database\Factories\DocumentTypeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Shared\Concerns\Auditable;
use Modules\Shared\Concerns\HasTranslatedName;

/**
 * @property string $id
 * @property string $name_ar
 * @property string|null $name_en
 * @property-read string $name
 * @property bool $visible_to_manager
 * @property bool $is_financial
 * @property bool $has_expiry
 * @property bool $is_active
 * @property string|null $code a system type's fixed code (null for HR-defined types)
 */
#[Fillable(['name_ar', 'name_en', 'visible_to_manager', 'is_financial', 'has_expiry', 'is_active'])]
#[UseFactory(DocumentTypeFactory::class)]
final class DocumentType extends Model
{
    use Auditable;

    /** @use HasFactory<DocumentTypeFactory> */
    use HasFactory;

    use HasTranslatedName;
    use HasUuids;

    /** Department managers may see documents of this type (financial types: never). */
    public function isVisibleToManager(): bool
    {
        return $this->visible_to_manager && ! $this->is_financial;
    }

    /** @return HasMany<EmployeeDocument, $this> */
    public function documents(): HasMany
    {
        return $this->hasMany(EmployeeDocument::class);
    }

    protected function casts(): array
    {
        return [
            'visible_to_manager' => 'boolean',
            'is_financial' => 'boolean',
            'has_expiry' => 'boolean',
            'is_active' => 'boolean',
        ];
    }
}
