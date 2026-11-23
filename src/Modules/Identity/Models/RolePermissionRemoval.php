<?php

declare(strict_types=1);

namespace Modules\Identity\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * V26: a role permission deliberately removed in the app (PUT roles/{id}/permissions). `identity:sync-role-defaults`
 * never re-adds it; a later re-grant in the app deletes the record. Keyed by the stable role / permission names.
 *
 * @property string $id
 * @property string $role_name
 * @property string $permission_name
 * @property string|null $removed_by_user_id
 * @property Carbon $removed_at
 */
#[Fillable(['role_name', 'permission_name', 'removed_by_user_id', 'removed_at'])]
final class RolePermissionRemoval extends Model
{
    use HasUuids;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['removed_at' => 'datetime'];
    }
}
