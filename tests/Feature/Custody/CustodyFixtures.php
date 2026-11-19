<?php

declare(strict_types=1);

/*
| Worker 3's custody fixture (Phase 4). Builds on the Requests fixture:
|   GM (manager: topManager) └── IT (manager: manager) └── employee, colleague
|   OPS: admin (administration), hr (hr), + storekeeper (storekeeper role)
| Custody is opened through the real CustodyRegistry from a (factory) handover line.
*/

use Modules\Custody\Contracts\CustodyRegistry;
use Modules\Custody\Models\CustodyRecord;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Organization\Models\Department;
use Modules\Store\Enums\RecipientType;
use Modules\Store\Models\Handover;
use Modules\Store\Models\HandoverLine;
use Modules\Store\Models\StoreItem;
use Modules\Store\Models\StoreItemUnit;

require_once __DIR__.'/../Requests/w3_needs_helpers.php';

if (! function_exists('w3CustodyWorld')) {
    function w3CustodyWorld(): stdClass
    {
        test()->travelTo('2026-11-24 10:00:00'); // Tuesday
        $w = w3NeedsWorld();
        $w->storekeeper = w3InDepartment(w3User(Role::Storekeeper), $w->ops);

        return $w;
    }

    /** Opens custody of $quantity of a returnable item (stock $stock) for an employee or a department. */
    function w3Custody(Employee|Department $holder, string $quantity = '3', ?StoreItem $item = null, ?StoreItemUnit $unit = null): CustodyRecord
    {
        $item ??= StoreItem::factory()->returnable()->withStock('10')->create();
        $isDepartment = $holder instanceof Department;

        $handover = Handover::factory()->create([
            'recipient_type' => $isDepartment ? RecipientType::Department : RecipientType::Employee,
            'recipient_employee_id' => $isDepartment ? null : $holder->id,
            'recipient_department_id' => $isDepartment ? $holder->id : null,
            'received_by_employee_id' => $isDepartment ? ($holder->manager_employee_id ?? Employee::factory()->inDepartment($holder)->create()->id) : $holder->id,
        ]);
        $line = HandoverLine::factory()->create([
            'handover_id' => $handover->id, 'item_id' => $item->id, 'unit_id' => $unit?->id, 'quantity' => $unit === null ? $quantity : '1',
        ]);

        return app(CustodyRegistry::class)->open($line->load('handover'));
    }

    function w3Serial(): array
    {
        $item = StoreItem::factory()->serialized()->withStock('0')->create();
        $unit = StoreItemUnit::factory()->inCustody()->create(['item_id' => $item->id]);

        return [$item, $unit];
    }
}
