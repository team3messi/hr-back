<?php

declare(strict_types=1);

namespace Modules\Calendar\Http\Requests;

use Illuminate\Support\Facades\Gate;
use Modules\Calendar\Models\Holiday;

final class ListHolidaysRequest extends ListRequest
{
    public function authorize(): bool
    {
        return Gate::allows('viewAny', Holiday::class);
    }

    protected function filterRules(): array
    {
        return [
            /**
             * Holidays whose stored dates fall in this year, plus yearly-repeating holidays entered
             * in an earlier year (returned with their stored dates).
             */
            'year' => ['sometimes', 'integer', 'between:1900,2200'],
        ];
    }

    public function year(): ?int
    {
        return $this->has('year') ? $this->integer('year') : null;
    }
}
