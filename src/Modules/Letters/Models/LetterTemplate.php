<?php

declare(strict_types=1);

namespace Modules\Letters\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Identity\Models\User;
use Modules\Letters\Enums\LetterKind;
use Modules\Shared\Concerns\Auditable;

/**
 * An HR-editable letter template (G1, audited). One ACTIVE template per kind; plain-text body with {{placeholders}}.
 *
 * @property string $id
 * @property LetterKind $kind
 * @property string $name_ar
 * @property string|null $name_en
 * @property string $body_ar
 * @property string|null $body_en
 * @property bool $is_active
 * @property string|null $updated_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['kind', 'name_ar', 'name_en', 'body_ar', 'body_en', 'is_active', 'updated_by_user_id'])]
final class LetterTemplate extends Model
{
    use Auditable;
    use HasUuids;

    /** @return BelongsTo<User, $this> */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_user_id');
    }

    protected function casts(): array
    {
        return [
            'kind' => LetterKind::class,
            'is_active' => 'boolean',
        ];
    }
}
