<?php

declare(strict_types=1);

namespace Modules\HrImports\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\HrImports\Models\HrImportRow;

/** @mixin HrImportRow */
final class HrImportRowResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            /** The Excel row number (header = 1). */
            'row' => $this->row,
            /** ok | error | needs_choice | skipped */
            'status' => $this->status,
            /**
             * Why the row is not ok (or what its conflict is), in the request language.
             *
             * @var list<array{code: string, params: array<string, string|int>, message: string}>
             */
            'errors' => array_map(fn (array $m): array => [...$m, 'params' => (object) $m['params']], $this->messages ?? []),
            /**
             * What needs the uploader's choice, or null: items [{type, updatable, …}]; `updatable` true when `update` fits.
             *
             * @var array{items: list<array{type: string, updatable: bool, employee_id?: string, department_id?: string}>, updatable: bool}|null
             */
            'conflict' => $this->conflict,
            /** skip | update, or null */
            'choice' => $this->choice,
            /**
             * The row's cell values by field (as read: values only, never a formula).
             *
             * @var array<string, string|int|float|bool|list<string>>
             */
            'values' => $this->data,
        ];
    }
}
