<?php

declare(strict_types=1);

namespace Modules\Custody\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Custody\Enums\CustodyCondition;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Store\Models\Handover;
use Modules\Store\Services\HandoverService;

/**
 * V54: HR records custody an employee ALREADY holds (handed out before the system, or outside a
 * request), without stock: one registration handover to the employee, who confirms it in the app. Lines as for a
 * room (RegisterRoomContents): a catalog item or an item typed by name, quantity, condition, serial, notes. All or
 * nothing.
 */
final readonly class RegisterEmployeeCustody
{
    public function __construct(
        private RegisterRoomContents $rooms,
        private HandoverService $handovers,
    ) {}

    /** @param  list<array{item_id: string|null, item_name: string|null, quantity: string, condition: CustodyCondition, serial: string|null, notes: string|null}>  $lines */
    public function handle(Employee $employee, array $lines, CarbonImmutable $givenOn, User $actor): Handover
    {
        if ($givenOn->lt($employee->hire_date->toDateString())) {
            throw ValidationException::withMessages(['given_on' => __('custody.given_before_hire', ['date' => $employee->hire_date->toDateString()])]);
        }

        return DB::transaction(fn (): Handover => $this->handovers->registerForEmployee($employee, $this->rooms->prepare($lines), $actor, $givenOn));
    }
}
