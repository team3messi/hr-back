<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Custody\Enums\CustodyCondition;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Store\Http\Requests\StoreFormRequest;

/** V54: HR (`inventory.manage`); an employee the caller may not see → 404 (route). */
final class RegisterEmployeeCustodyRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && $user->can(Permission::InventoryManage->value);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** Y-m-d, the day the items were handed to the employee; default today, never in the future. */
            'given_on' => ['sometimes', 'date_format:Y-m-d', 'before_or_equal:today'],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            /** A catalog item (active, returnable), or `item_name` instead. */
            'lines.*.item_id' => ['required_without:lines.*.item_name', 'nullable', 'uuid'],
            /** An item by exact name; unknown → a new returnable catalog item with zero stock. */
            'lines.*.item_name' => ['required_without:lines.*.item_id', 'nullable', 'string', 'max:200'],
            'lines.*.quantity' => ['required', StoreFormRequest::QUANTITY],
            /** new | used | damaged */
            'lines.*.condition' => ['required', Rule::enum(CustodyCondition::class)],
            /** Free-text serial number. */
            'lines.*.serial' => ['sometimes', 'nullable', 'string', 'max:100'],
            'lines.*.notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }

    public function givenOn(): CarbonImmutable
    {
        return $this->filled('given_on') ? CarbonImmutable::parse($this->string('given_on')->toString()) : CarbonImmutable::today();
    }

    /** @return list<array{item_id: string|null, item_name: string|null, quantity: string, condition: CustodyCondition, serial: string|null, notes: string|null}> */
    public function lines(): array
    {
        $lines = [];

        foreach (array_keys($this->array('lines')) as $i) {
            $lines[] = [
                'item_id' => $this->filled("lines.{$i}.item_id") ? $this->string("lines.{$i}.item_id")->toString() : null,
                'item_name' => $this->filled("lines.{$i}.item_name") ? $this->string("lines.{$i}.item_name")->toString() : null,
                'quantity' => $this->string("lines.{$i}.quantity")->toString(),
                'condition' => CustodyCondition::from($this->string("lines.{$i}.condition")->toString()),
                'serial' => $this->filled("lines.{$i}.serial") ? $this->string("lines.{$i}.serial")->trim()->toString() : null,
                'notes' => $this->filled("lines.{$i}.notes") ? $this->string("lines.{$i}.notes")->toString() : null,
            ];
        }

        return $lines;
    }
}
