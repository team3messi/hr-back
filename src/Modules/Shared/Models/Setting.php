<?php

declare(strict_types=1);

namespace Modules\Shared\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Key/value system setting. Read and write through the Settings service, never directly.
 *
 * @property string $key
 * @property mixed $value
 * @property string|null $updated_by_user_id
 */
#[Table('settings', key: 'key', keyType: 'string', incrementing: false)]
#[Fillable(['key', 'value', 'updated_by_user_id'])]
final class Setting extends Model
{
    protected function casts(): array
    {
        return [
            'value' => 'json',
        ];
    }
}
