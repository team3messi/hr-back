<?php

declare(strict_types=1);

namespace Modules\Store\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Gate;
use Modules\Store\Models\ItemRequest;

final class RequestHandoverRequest extends StoreFormRequest
{
    public function authorize(): bool
    {
        $request = $this->route('itemRequest');

        return $request instanceof ItemRequest && Gate::allows('handOver', $request);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.line_id' => ['required', 'uuid', 'distinct'],
            /** ≤ what remains on the line; partial handovers are allowed. */
            'lines.*.quantity' => ['required', self::QUANTITY],
            /** Serial-tracked items: the units handed over (count = quantity). */
            'lines.*.unit_ids' => ['sometimes', 'array'],
            'lines.*.unit_ids.*' => ['uuid', 'distinct'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }

    /** @return list<array{line_id: string, quantity: string, unit_ids: list<string>}> */
    public function lines(): array
    {
        $lines = [];

        foreach (array_keys($this->array('lines')) as $i) {
            $lines[] = [
                'line_id' => $this->string("lines.{$i}.line_id")->toString(),
                'quantity' => $this->string("lines.{$i}.quantity")->toString(),
                'unit_ids' => $this->strings("lines.{$i}.unit_ids"),
            ];
        }

        return $lines;
    }
}
