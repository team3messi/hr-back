<?php

declare(strict_types=1);

namespace Modules\Calendar\Http\Requests;

use Illuminate\Support\Facades\Gate;
use Modules\Calendar\Models\WorkSchedule;

final class ListSchedulesRequest extends ListRequest
{
    public function authorize(): bool
    {
        return Gate::allows('viewAny', WorkSchedule::class);
    }

    protected function filterRules(): array
    {
        return [
            /** Only active (true) or inactive (false) schedules. */
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function isActiveFilter(): ?bool
    {
        return $this->has('is_active') ? $this->boolean('is_active') : null;
    }
}
