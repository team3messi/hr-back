<?php

declare(strict_types=1);

namespace Modules\Shared\Http\Requests\Concerns;

use Illuminate\Foundation\Http\FormRequest;

/**
 * `per_page` query parameter for list endpoints: default 15, max 100.
 *
 * @mixin FormRequest
 */
trait HasPagination
{
    /** @return array<string, list<string>> */
    protected function paginationRules(): array
    {
        return ['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']];
    }

    public function perPage(): int
    {
        return $this->integer('per_page', 15);
    }
}
