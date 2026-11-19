<?php

declare(strict_types=1);

namespace Modules\Store\Http\Requests;

use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;

/** Units and movements of an item: store.view_all. */
final class ViewStockRequest extends ListRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && $user->can(Permission::StoreViewAll->value);
    }

    protected function filterRules(): array
    {
        return ['status' => ['sometimes', 'in:in_stock,in_custody,written_off']];
    }
}
