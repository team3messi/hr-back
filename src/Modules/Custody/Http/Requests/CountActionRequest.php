<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\Custody\Models\DepartmentCustodyFollower;
use Modules\Custody\Models\InventoryCount;
use Modules\Custody\Policies\CustodyPolicy;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Shared\Services\OwnRecordGuard;

/**
 * Count actions on the route's `count`: fill lines / submit (the follow-up person or the department's managers),
 * review (inventory.manage). Authorized before validation.
 */
final class CountActionRequest extends FormRequest
{
    public function authorize(): bool
    {
        if ($this->routeIs('custody.counts.review')) {
            $user = $this->user();
            $count = $this->route('count');

            // Security audit G-43 / H-04: whoever counted never reviews their own count.
            if (! $user instanceof User || ! $user->can(Permission::InventoryManage->value)) {
                return false;
            }

            if (! $count instanceof InventoryCount) {
                return true;
            }

            // Whoever counted = whoever submitted, or the department's follow-up person (who fills the lines).
            $follower = DepartmentCustodyFollower::query()->where('department_id', $count->department_id)->value('employee_id');

            return ! OwnRecordGuard::same($count->counted_by_employee_id, $user->employee_id)
                && ! OwnRecordGuard::same(is_string($follower) ? $follower : null, $user->employee_id);
        }

        return Gate::allows(CustodyPolicy::FILL_COUNT, [$this->route('count')]);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        if ($this->routeIs('custody.counts.lines')) {
            return [
                'lines' => ['required', 'array', 'min:1'],
                'lines.*.id' => ['required', 'uuid'],
                'lines.*.counted_quantity' => ['required', 'numeric', 'min:0', 'decimal:0,3'],
                /** good | damaged */
                'lines.*.condition' => ['sometimes', 'nullable', Rule::in(['good', 'damaged'])],
                'lines.*.note' => ['sometimes', 'nullable', 'string', 'max:1000'],
            ];
        }

        return ['notes' => ['sometimes', 'nullable', 'string', 'max:2000']];
    }

    /** @return list<array{id: string, counted_quantity: string, condition: string|null, note: string|null}> */
    public function lines(): array
    {
        $lines = [];

        foreach (array_keys($this->array('lines')) as $i) {
            $lines[] = [
                'id' => $this->string("lines.{$i}.id")->toString(),
                'counted_quantity' => $this->string("lines.{$i}.counted_quantity")->toString(),
                'condition' => $this->filled("lines.{$i}.condition") ? $this->string("lines.{$i}.condition")->toString() : null,
                'note' => $this->filled("lines.{$i}.note") ? $this->string("lines.{$i}.note")->toString() : null,
            ];
        }

        return $lines;
    }

    public function notes(): ?string
    {
        return $this->filled('notes') ? $this->string('notes')->toString() : null;
    }
}
