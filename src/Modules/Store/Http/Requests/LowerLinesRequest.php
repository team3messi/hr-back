<?php

declare(strict_types=1);

namespace Modules\Store\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Gate;
use Modules\Store\Models\ItemRequest;

final class LowerLinesRequest extends StoreFormRequest
{
    public function authorize(): bool
    {
        $request = $this->route('itemRequest');

        return $request instanceof ItemRequest && Gate::allows('lower', $request);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.line_id' => ['required', 'uuid', 'distinct'],
            /** New approved quantity: 0 ≤ q ≤ requested (never raised). */
            'lines.*.quantity' => ['required', self::QUANTITY],
            'lines.*.note' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }

    /** @return list<array{line_id: string, quantity: string, note: string|null}> */
    public function changes(): array
    {
        $changes = [];

        foreach (array_keys($this->array('lines')) as $i) {
            $changes[] = [
                'line_id' => $this->string("lines.{$i}.line_id")->toString(),
                'quantity' => $this->string("lines.{$i}.quantity")->toString(),
                'note' => $this->filled("lines.{$i}.note") ? $this->string("lines.{$i}.note")->toString() : null,
            ];
        }

        return $changes;
    }
}
