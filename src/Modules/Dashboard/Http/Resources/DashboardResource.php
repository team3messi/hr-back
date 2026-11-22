<?php

declare(strict_types=1);

namespace Modules\Dashboard\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property list<array{key: string, kind: string, value: mixed, link?: string, as_of: string}> $resource
 */
final class DashboardResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            /**
             * kind `count`: value is an integer, link the list it counts. kind `grouped`: value is a list of entries
             * {group?, key, label?, value, link?} (or {key, below} when a count under `below` is withheld). kind `value`:
             * a number or a status, no link. as_of: when the widget was computed (ISO 8601).
             *
             * @var list<array{key: string, kind: 'count'|'value'|'grouped', value: int|float|string|null|list<array{group?: 'department'|'employment_type', key: string, label?: string|null, value?: int, below?: int|null, link?: string}>, link?: string, as_of: string}>
             */
            'widgets' => $this->resource,
        ];
    }
}
