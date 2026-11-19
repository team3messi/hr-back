<?php

declare(strict_types=1);

namespace Modules\Calendar\Http\Requests;

use Illuminate\Support\Facades\Gate;
use Modules\Calendar\Models\ScheduleOverride;

final class ListOverridesRequest extends ListRequest
{
    public function authorize(): bool
    {
        return Gate::allows('viewAny', ScheduleOverride::class);
    }

    protected function filterRules(): array
    {
        return [
            /** Only overrides whose period covers this date (Y-m-d). */
            'active_on' => ['sometimes', 'date_format:Y-m-d'],
        ];
    }

    public function activeOn(): ?string
    {
        return $this->has('active_on') ? $this->string('active_on')->toString() : null;
    }
}
