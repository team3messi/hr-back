<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Modules\Custody\Enums\CustodyCondition;
use Modules\Custody\Models\DepartmentCustodyFollower;
use Modules\Custody\Models\InventoryCount;
use Modules\Custody\Policies\CustodyPolicy;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Shared\Services\OwnRecordGuard;
use Modules\Store\Services\Decimal;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Count actions on the route's `count`: fill lines / submit (the follow-up person or the department's managers; a room
 * count: the room's responsible only, R6), review (inventory.manage, never by whoever counted or signed). A room count
 * the caller may not see answers 404 (R11, M-1). Authorized before validation.
 */
final class CountActionRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $count = $this->route('count');

        if ($count instanceof InventoryCount && $count->room_id !== null
            && ! ($user instanceof User && app(CustodyPolicy::class)->viewRoomCount($user, $count))) {
            throw new NotFoundHttpException;
        }

        if ($this->routeIs('custody.counts.review')) {
            // Security audit G-43 / H-04: whoever counted never reviews their own count.
            if (! $user instanceof User || ! $user->can(Permission::InventoryManage->value)) {
                return false;
            }

            if (! $count instanceof InventoryCount) {
                return true;
            }

            // Whoever counted = whoever submitted, or signed (a room count), or the department's follow-up person (who fills the lines).
            $follower = DepartmentCustodyFollower::query()->where('department_id', $count->department_id)->value('employee_id');

            return ! OwnRecordGuard::same($count->counted_by_employee_id, $user->employee_id)
                && ! OwnRecordGuard::same($count->signed_by_employee_id, $user->employee_id)
                && ! OwnRecordGuard::same(is_string($follower) ? $follower : null, $user->employee_id);
        }

        return Gate::allows(CustodyPolicy::FILL_COUNT, [$count]);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $room = $this->isRoomCount();

        if ($this->routeIs('custody.counts.lines')) {
            return [
                'lines' => ['required', 'array', 'min:1'],
                'lines.*.id' => ['required', 'uuid'],
                'lines.*.counted_quantity' => ['required', 'numeric', 'min:0', 'decimal:0,3'],
                /** good | damaged; a room count: new | used | damaged (null = as recorded). */
                'lines.*.condition' => ['sometimes', 'nullable', $room ? Rule::enum(CustodyCondition::class) : Rule::in(['good', 'damaged'])],
                /**
                 * A room count only (R5, R6): the counted quantity split by condition, 2–10 parts summing to counted_quantity
                 * (e.g. 3 chairs: 2 new + 1 damaged). Replaces `condition` for that line.
                 */
                'lines.*.conditions' => $room ? ['sometimes', 'nullable', 'array', 'min:2', 'max:10'] : ['prohibited'],
                'lines.*.conditions.*.condition' => ['required', Rule::enum(CustodyCondition::class), 'distinct'],
                'lines.*.conditions.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
                'lines.*.note' => ['sometimes', 'nullable', 'string', 'max:1000'],
            ];
        }

        if ($this->routeIs('custody.counts.submit') && $room) {
            return [
                /** R6: the room's responsible re-enters their password: the electronic signature. */
                'password' => ['required', 'string', 'max:255'],
                'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            ];
        }

        return ['notes' => ['sometimes', 'nullable', 'string', 'max:2000']];
    }

    /** @return array<int, callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if (! $this->routeIs('custody.counts.lines') || $validator->errors()->isNotEmpty()) {
                return;
            }

            foreach ($this->lines() as $i => $line) {
                if ($line['conditions'] === null) {
                    continue;
                }

                $sum = array_reduce($line['conditions'], fn (string $carry, array $part): string => Decimal::add($carry, $part['quantity']), '0');

                if (Decimal::cmp($sum, $line['counted_quantity']) !== 0) {
                    $validator->errors()->add("lines.{$i}.conditions", __('custody.room_counts.conditions_sum'));
                }
            }
        }];
    }

    /** @return list<array{id: string, counted_quantity: string, condition: string|null, conditions: list<array{condition: string, quantity: string}>|null, note: string|null}> */
    public function lines(): array
    {
        $lines = [];

        foreach (array_keys($this->array('lines')) as $i) {
            $conditions = null;

            if ($this->filled("lines.{$i}.conditions")) {
                $conditions = [];

                foreach (array_keys($this->array("lines.{$i}.conditions")) as $j) {
                    $conditions[] = [
                        'condition' => $this->string("lines.{$i}.conditions.{$j}.condition")->toString(),
                        'quantity' => $this->string("lines.{$i}.conditions.{$j}.quantity")->toString(),
                    ];
                }
            }

            $lines[] = [
                'id' => $this->string("lines.{$i}.id")->toString(),
                'counted_quantity' => $this->string("lines.{$i}.counted_quantity")->toString(),
                'condition' => $this->filled("lines.{$i}.condition") ? $this->string("lines.{$i}.condition")->toString() : null,
                'conditions' => $conditions,
                'note' => $this->filled("lines.{$i}.note") ? $this->string("lines.{$i}.note")->toString() : null,
            ];
        }

        return $lines;
    }

    public function notes(): ?string
    {
        return $this->filled('notes') ? $this->string('notes')->toString() : null;
    }

    public function password(): ?string
    {
        return $this->filled('password') ? $this->string('password')->toString() : null;
    }

    private function isRoomCount(): bool
    {
        $count = $this->route('count');

        return $count instanceof InventoryCount && $count->room_id !== null;
    }
}
