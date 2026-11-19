<?php

declare(strict_types=1);

namespace Modules\Identity\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Spatie\Permission\Models\Role;

/**
 * @mixin Role
 */
final class RoleResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            /** Translated display name. */
            'label' => __('identity.roles.'.$this->name),
            /** @var list<string> */
            'permissions' => $this->permissions->pluck('name')->sort()->values()->all(),
        ];
    }
}
