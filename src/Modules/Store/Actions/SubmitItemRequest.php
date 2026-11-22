<?php

declare(strict_types=1);

namespace Modules\Store\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Custody\Models\DepartmentCustodyFollower;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Shared\Services\DocumentNumber;
use Modules\Store\Enums\ItemRequestStatus;
use Modules\Store\Models\ItemRequest;
use Modules\Store\Models\ItemRequestLine;
use Modules\Store\Models\StoreItem;
use Modules\Store\Services\Quantity;
use Modules\Workflow\Services\ApprovalEngine;

/**
 * Submits an item request (K1, K5) on the approval engine (department manager → HR).
 *  - Personal: for oneself, or by a manager on behalf of staff of their subtree (the manager step is skipped, D4).
 *  - Shared (for_department_id): only by the department's manager or its custody follow-up person, for that
 *    department.
 * Lines: active items, one line per item, quantities valid for the item's unit. Nothing leaves the stock until a
 * handover.
 *
 * @phpstan-type Line array{item_id: string, quantity: string}
 */
final readonly class SubmitItemRequest
{
    public function __construct(private ApprovalEngine $engine, private DocumentNumber $numbers) {}

    /** @param  list<array{item_id: string, quantity: string}>  $lines */
    public function handle(User $submitter, Employee $employee, ?string $forDepartmentId, array $lines, ?string $reason): ItemRequest
    {
        if ($forDepartmentId !== null) {
            $this->assertMaySubmitShared($submitter, $employee, $forDepartmentId);
        }

        $prepared = [];

        foreach ($lines as $i => $line) {
            $item = StoreItem::query()->where('is_active', true)->find($line['item_id']);

            if (! $item instanceof StoreItem) {
                throw ValidationException::withMessages(["lines.{$i}.item_id" => __('store.item_inactive')]);
            }

            if (isset($prepared[$item->id])) {
                throw ValidationException::withMessages(["lines.{$i}.item_id" => __('store.item_twice')]);
            }

            $prepared[$item->id] = Quantity::valid($item, $line['quantity'], "lines.{$i}.quantity");
        }

        $request = DB::transaction(function () use ($submitter, $employee, $forDepartmentId, $prepared, $reason): ItemRequest {
            $request = ItemRequest::query()->create([
                // G-36 (PDF: "record … the request number"): IR-YYYY-NNNN, sequential per year, inside this transaction.
                'number' => $this->numbers->next('item_request', 'IR'),
                'employee_id' => $employee->id,
                'for_department_id' => $forDepartmentId,
                'reason' => $reason,
                'status' => ItemRequestStatus::Pending,
                'submitted_by_user_id' => $submitter->id,
            ]);

            foreach ($prepared as $itemId => $quantity) {
                ItemRequestLine::query()->create([
                    'item_request_id' => $request->id,
                    'item_id' => $itemId,
                    'quantity_requested' => $quantity,
                    'quantity_handed_over' => '0',
                ]);
            }

            $this->engine->submit($request, $submitter);

            return $request;
        });

        return $request->refresh()->load(ShowItemRequest::RELATIONS);
    }

    /** K1: shared custody is requested by the department's manager or its follow-up person, for themselves. */
    private function assertMaySubmitShared(User $submitter, Employee $employee, string $departmentId): void
    {
        $department = Department::query()->find($departmentId);
        $follower = DepartmentCustodyFollower::query()->where('department_id', $departmentId)->value('employee_id');
        $allowed = $department instanceof Department
            && $submitter->employee_id === $employee->id
            && ($department->manager_employee_id === $employee->id || $follower === $employee->id);

        if (! $allowed) {
            throw ValidationException::withMessages(['for_department_id' => __('store.shared_not_allowed')]);
        }
    }
}
