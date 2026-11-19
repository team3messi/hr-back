<?php

declare(strict_types=1);

namespace Modules\Leave\Http\Requests;

use Illuminate\Support\Facades\Gate;
use Modules\Leave\Models\LeaveType;

final class ListLeaveTypesRequest extends ListRequest
{
    public function authorize(): bool
    {
        return Gate::allows('viewAny', LeaveType::class);
    }

    protected function filterRules(): array
    {
        return [
            /** Only active (true) or only inactive (false) types. */
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function activeFilter(): ?bool
    {
        return $this->has('is_active') ? $this->boolean('is_active') : null;
    }
}
