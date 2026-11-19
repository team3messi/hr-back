<?php

declare(strict_types=1);

use Database\Seeders\LeaveSetupSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Store\Enums\StockMovementType;
use Modules\Store\Models\ItemRequest;
use Modules\Store\Models\StoreItem;
use Modules\Store\Services\StockLedger;
use Modules\Workflow\Enums\StepStatus;
use Modules\Workflow\Services\ApprovalEngine;

require_once __DIR__.'/../Employees/Support/helpers.php';

/*
| Helpers for the Store tests (worker 2). Prefixed `st`. LeaveSetupSeeder also seeds the store_item chain
| (department manager → Administration).
*/

if (! function_exists('stSetup')) {
    /** @return array{department: Department, manager: Employee, managerUser: User, employee: Employee, user: User, admin: User, keeper: User, hr: User} */
    function stSetup(): array
    {
        test()->seed([RolesAndPermissionsSeeder::class, LeaveSetupSeeder::class]);
        $department = Department::factory()->create();
        $manager = Employee::factory()->inDepartment($department)->create();
        w2MakeManager($manager, $department);
        $employee = Employee::factory()->inDepartment($department)->create();

        return [
            'department' => $department,
            'manager' => $manager,
            'managerUser' => w2User(employee: $manager),
            'employee' => $employee,
            'user' => w2User(employee: $employee),
            'admin' => w2User([Role::Administration]),
            'keeper' => w2User([Role::Storekeeper]),
            'hr' => w2User([Role::Hr]),
        ];
    }

    /** Puts stock in through the real ledger (a receipt). */
    function stStock(StoreItem $item, string $quantity): void
    {
        DB::transaction(fn () => app(StockLedger::class)->post($item, StockMovementType::Receipt, $quantity, null));
        $item->refresh();
    }

    function stApprove(ItemRequest $request, User $user): void
    {
        $step = $request->approvalInstance()->firstOrFail()->steps()->where('status', StepStatus::Pending)->firstOrFail();
        app(ApprovalEngine::class)->approve($step, $user);
    }
}
