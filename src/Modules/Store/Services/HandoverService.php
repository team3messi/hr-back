<?php

declare(strict_types=1);

namespace Modules\Store\Services;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Custody\Contracts\CustodyRegistry;
use Modules\Custody\Enums\CustodyCondition;
use Modules\Custody\Models\CustodyRecord;
use Modules\Custody\Models\Room;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Services\OwnRecordGuard;
use Modules\Store\Enums\HandoverKind;
use Modules\Store\Enums\ItemRequestStatus;
use Modules\Store\Enums\RecipientType;
use Modules\Store\Enums\StockMovementType;
use Modules\Store\Events\HandoverRecorded;
use Modules\Store\Models\Handover;
use Modules\Store\Models\HandoverLine;
use Modules\Store\Models\ItemRequest;
use Modules\Store\Models\ItemRequestLine;
use Modules\Store\Models\StoreItem;
use Modules\Store\Models\StoreItemUnit;

/**
 * Handovers (K2, K5, K8): the ONLY stock-out for requested items. In one transaction: every item row is locked
 * (id order), each line goes through StockLedger (≥ 0), the record gets the next HO-YYYY-NNNN number, a RETURNABLE
 * line opens custody (CustodyRegistry::open, one record per line; a serial unit is its own line), and
 * HandoverRecorded is dispatched after commit to tell the receiving employee (no acknowledgment is needed).
 *
 * Line input: ['item_id' => ..., 'quantity' => '2', 'unit_ids' => [...]] (unit_ids required for serial-tracked
 * items, their count = the quantity); for a request, 'line_id' instead of 'item_id'.
 */
final readonly class HandoverService
{
    public function __construct(
        private StockLedger $ledger,
        private DocumentNumber $numbers,
        private AuditLogger $audit,
    ) {}

    /**
     * Hands over (part of) an approved request: quantities ≤ what remains per line. Personal → the employee;
     * shared → the department, received by the requester.
     *
     * @param  list<array{line_id: string, quantity: string, unit_ids?: list<string>}>  $lines
     */
    public function forRequest(ItemRequest $request, array $lines, User $actor, ?string $notes): Handover
    {
        return DB::transaction(function () use ($request, $lines, $actor, $notes): Handover {
            $request = ItemRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();

            if (! in_array($request->status, [ItemRequestStatus::Approved, ItemRequestStatus::PartiallyHandedOver], true)) {
                throw ValidationException::withMessages(['item_request' => __('store.request_not_ready')]);
            }

            // The requester must still be employed (shared requests: the receiving requester too).
            if (! $this->isActive($request->employee_id)) {
                throw ValidationException::withMessages(['item_request' => __('store.requester_inactive')]);
            }

            /** @var array<string, ItemRequestLine> $requestLines */
            $requestLines = $request->lines()->with('item')->get()->keyBy('id')->all();
            $prepared = [];

            foreach ($lines as $i => $input) {
                $line = $requestLines[$input['line_id']] ?? null;

                if (! $line instanceof ItemRequestLine) {
                    throw ValidationException::withMessages(["lines.{$i}.line_id" => __('store.line_not_of_request')]);
                }

                $quantity = Quantity::valid($line->item, $input['quantity'], "lines.{$i}.quantity");

                if (Decimal::cmp($quantity, $line->remaining()) > 0) {
                    throw ValidationException::withMessages(["lines.{$i}.quantity" => __('store.more_than_remaining', ['remaining' => Decimal::display($line->remaining())])]);
                }

                $prepared[] = ['item' => $line->item, 'quantity' => $quantity, 'unit_ids' => $input['unit_ids'] ?? [], 'request_line' => $line, 'index' => $i];
            }

            $handover = $this->record(
                $request->isShared() ? RecipientType::Department : RecipientType::Employee,
                $request->for_department_id ?? $request->employee_id,
                $request->employee_id,
                $prepared,
                $actor,
                reason: null,
                notes: $notes,
                request: $request,
            );

            $this->refreshStatus($request);

            return $handover;
        });
    }

    /**
     * Direct handover without a request (K5, e.g. a new-hire kit): reason required, audited. A department handover may
     * place the custody in one of that department's active rooms (R4-1); any other room → 422 `room_id`.
     *
     * @param  list<array{item_id: string, quantity: string, unit_ids?: list<string>}>  $lines
     */
    public function direct(RecipientType $type, string $recipientId, ?string $receivedByEmployeeId, array $lines, User $actor, string $reason, ?string $notes, ?string $roomId = null): Handover
    {
        return DB::transaction(function () use ($type, $recipientId, $receivedByEmployeeId, $lines, $actor, $reason, $notes, $roomId): Handover {
            self::assertRoomOf($type, $recipientId, $roomId);
            $receivedBy = $this->receiver($type, $recipientId, $receivedByEmployeeId);
            $prepared = [];

            foreach ($lines as $i => $input) {
                $item = StoreItem::query()->where('is_active', true)->find($input['item_id']);

                if (! $item instanceof StoreItem) {
                    throw ValidationException::withMessages(["lines.{$i}.item_id" => __('store.item_inactive')]);
                }

                $prepared[] = ['item' => $item, 'quantity' => Quantity::valid($item, $input['quantity'], "lines.{$i}.quantity"), 'unit_ids' => $input['unit_ids'] ?? [], 'request_line' => null, 'index' => $i];
            }

            return $this->record($type, $recipientId, $receivedBy, $prepared, $actor, $reason, $notes, roomId: $roomId);
        });
    }

    /**
     * K8 transfer, inside the custody module's transaction: a new numbered handover to the new holder with one line
     * (same item / unit / quantity) and NO stock movement, then a new custody record. The caller closes $from.
     * Department custody may go to a room of that department (R9: moving between rooms is a transfer); the record keeps
     * its serial and notes, and its condition while it stays department custody.
     */
    public function transfer(CustodyRecord $from, string $toHolderType, string $toHolderId, string $receivedByEmployeeId, User $actor, ?string $notes, ?string $roomId = null): Handover
    {
        return DB::transaction(function () use ($from, $toHolderType, $toHolderId, $receivedByEmployeeId, $actor, $notes, $roomId): Handover {
            $type = RecipientType::from($toHolderType);
            self::assertRoomOf($type, $toHolderId, $roomId);
            $own = $actor->employee_id;

            // Security audit G-11 / H-04: never a custody transfer to oneself (as the new holder or the receiver).
            if ($own !== null && (OwnRecordGuard::same($receivedByEmployeeId, $own) || ($type === RecipientType::Employee && OwnRecordGuard::same($toHolderId, $own)))) {
                throw ValidationException::withMessages(['to_holder_id' => __('store.handover_to_self')]);
            }

            $handover = Handover::query()->create([
                'number' => $this->numbers->next('handover', 'HO'),
                'recipient_type' => $type,
                'recipient_employee_id' => $type === RecipientType::Employee ? $toHolderId : null,
                'recipient_department_id' => $type === RecipientType::Department ? $toHolderId : null,
                'received_by_employee_id' => $receivedByEmployeeId,
                'handed_over_by_user_id' => $actor->id,
                'handed_over_at' => now(),
                'reason' => 'transfer',
                'notes' => $notes,
                'transferred_from_custody_id' => $from->id,
                'room_id' => $roomId,
            ]);

            $line = HandoverLine::query()->create([
                'handover_id' => $handover->id,
                'item_id' => $from->getAttribute('item_id'),
                'unit_id' => $from->getAttribute('unit_id'),
                'quantity' => $from->getAttribute('quantity'),
            ]);
            $line->setRelation('handover', $handover);
            app(CustodyRegistry::class)->open($line, [
                'condition' => $type === RecipientType::Department ? $from->condition : null,
                'serial' => $from->serial,
                'notes' => $from->notes,
            ]);

            HandoverRecorded::dispatch($handover->id);

            return $handover;
        });
    }

    /**
     * R4-2 registration handover: records what is already in a room, WITHOUT stock. A numbered handover (kind
     * registration) to the room's department, received by the room's department head, one line per input and one
     * department custody record each, in the room, with its condition / serial / notes. Items are returnable and
     * resolved by the caller (HR, RegisterRoomContents). The head acknowledges it as any handover (K2).
     *
     * @param  list<array{item: StoreItem, quantity: string, condition: CustodyCondition, serial: string|null, notes: string|null}>  $lines
     */
    public function registration(Room $room, array $lines, User $actor): Handover
    {
        return DB::transaction(function () use ($room, $lines, $actor): Handover {
            if ($lines === []) {
                throw ValidationException::withMessages(['lines' => __('store.lines_required')]);
            }

            $receivedBy = $room->headEmployeeId();

            if ($receivedBy === null || ! $this->isActive($receivedBy)) {
                throw ValidationException::withMessages(['room' => __('store.receiver_required')]);
            }

            // V50: no self check here. A registration moves no stock, it records what is already in the room, so HR
            // may register the room of a department they head (G-11 / H-04 still hold for every other handover).

            $handover = Handover::query()->create([
                'number' => $this->numbers->next('handover', 'HO'),
                'kind' => HandoverKind::Registration,
                'recipient_type' => RecipientType::Department,
                'recipient_department_id' => $room->department_id,
                'received_by_employee_id' => $receivedBy,
                'handed_over_by_user_id' => $actor->id,
                'handed_over_at' => now(),
                'reason' => 'registration',
                'room_id' => $room->id,
            ]);

            foreach ($lines as $input) {
                $line = HandoverLine::query()->create([
                    'handover_id' => $handover->id,
                    'item_id' => $input['item']->id,
                    'quantity' => $input['quantity'],
                ]);
                $line->setRelation('handover', $handover);
                app(CustodyRegistry::class)->open($line, ['condition' => $input['condition'], 'serial' => $input['serial'], 'notes' => $input['notes']]);
            }

            HandoverRecorded::dispatch($handover->id);

            return $handover->load('lines');
        });
    }

    /**
     * V54 registration handover to an employee: records custody the employee ALREADY holds (given before the system),
     * WITHOUT stock. A numbered handover (kind registration) to the employee, received by the employee themself and
     * dated the day it was given; one employee custody record per line with its condition / serial / notes. Items are
     * returnable and resolved by the caller (RegisterEmployeeCustody). The employee acknowledges it as any handover
     * (K2). Never to oneself (G-11 / H-04), and only to an active employee.
     *
     * @param  list<array{item: StoreItem, quantity: string, condition: CustodyCondition, serial: string|null, notes: string|null}>  $lines
     */
    public function registerForEmployee(Employee $employee, array $lines, User $actor, CarbonImmutable $givenOn): Handover
    {
        return DB::transaction(function () use ($employee, $lines, $actor, $givenOn): Handover {
            if ($lines === []) {
                throw ValidationException::withMessages(['lines' => __('store.lines_required')]);
            }

            if ($actor->employee_id !== null && OwnRecordGuard::same($employee->id, $actor->employee_id)) {
                throw ValidationException::withMessages(['employee' => __('store.handover_to_self')]);
            }

            if (! $this->isActive($employee->id)) {
                throw ValidationException::withMessages(['employee' => __('custody.employee_not_active')]);
            }

            $handover = Handover::query()->create([
                'number' => $this->numbers->next('handover', 'HO'),
                'kind' => HandoverKind::Registration,
                'recipient_type' => RecipientType::Employee,
                'recipient_employee_id' => $employee->id,
                'received_by_employee_id' => $employee->id,
                'handed_over_by_user_id' => $actor->id,
                'handed_over_at' => $givenOn->startOfDay(),
                'reason' => 'registration',
            ]);

            foreach ($lines as $input) {
                $line = HandoverLine::query()->create([
                    'handover_id' => $handover->id,
                    'item_id' => $input['item']->id,
                    'quantity' => $input['quantity'],
                ]);
                $line->setRelation('handover', $handover);
                app(CustodyRegistry::class)->open($line, ['condition' => $input['condition'], 'serial' => $input['serial'], 'notes' => $input['notes']]);
            }

            HandoverRecorded::dispatch($handover->id);

            return $handover->load('lines');
        });
    }

    /** R4 / R9: a room is given only for department custody, and must be an active room of that department (422 `room_id`). */
    public static function assertRoomOf(RecipientType $type, string $departmentId, ?string $roomId): void
    {
        if ($roomId === null) {
            return;
        }

        $room = Room::query()->where('is_active', true)->find($roomId);

        if ($type !== RecipientType::Department || ! $room instanceof Room || ! OwnRecordGuard::same($room->department_id, $departmentId)) {
            throw ValidationException::withMessages(['room_id' => __('store.room_not_of_department')]);
        }
    }

    /**
     * Store workbook import (D3, D5, D6), inside the import's transaction: one numbered handover of one line, dated on
     * the file's day and acknowledged on paper. The stock movement is recorded now, names the import and keeps the
     * file's date; a returnable item opens custody (opened_at = the file's day), a consumable does not. No per-handover
     * notification (the import sends one summary per recipient). The caller (store.import) resolved the recipient and
     * receiver; serial-tracked items are never imported (hand them over on screen).
     */
    public function imported(string $importId, RecipientType $type, string $recipientId, string $receivedBy, StoreItem $item, string $quantity, CarbonImmutable $on, User $actor, ?string $notes): Handover
    {
        return DB::transaction(function () use ($importId, $type, $recipientId, $receivedBy, $item, $quantity, $on, $actor, $notes): Handover {
            $own = $actor->employee_id;

            if ($own !== null && (OwnRecordGuard::same($receivedBy, $own) || ($type === RecipientType::Employee && OwnRecordGuard::same($recipientId, $own)))) {
                throw ValidationException::withMessages(['recipient_id' => __('store.handover_to_self')]);
            }

            if ($item->track_serials) {
                throw ValidationException::withMessages(['item_id' => __('store.units_count_mismatch')]);
            }

            $handedOverAt = $on->startOfDay();
            $handover = Handover::query()->create([
                'number' => $this->numbers->next('handover', 'HO'),
                'recipient_type' => $type,
                'recipient_employee_id' => $type === RecipientType::Employee ? $recipientId : null,
                'recipient_department_id' => $type === RecipientType::Department ? $recipientId : null,
                'received_by_employee_id' => $receivedBy,
                'handed_over_by_user_id' => $actor->id,
                'handed_over_at' => $handedOverAt,
                'notes' => $notes,
                'acknowledged_at' => $handedOverAt,
                'acknowledged_on_paper' => true,
                'store_import_id' => $importId,
            ]);

            $movement = $this->ledger->post($item, StockMovementType::Handover, $quantity, $actor, [
                'handover_id' => $handover->id,
                'store_import_id' => $importId,
                'occurred_on' => $on->toDateString(),
            ]);

            $line = HandoverLine::query()->create([
                'handover_id' => $handover->id,
                'item_id' => $item->id,
                'quantity' => $movement->quantity,
                'stock_movement_id' => $movement->id,
            ]);

            if ($item->isReturnable()) {
                $line->setRelation('handover', $handover);
                app(CustodyRegistry::class)->open($line);
            }

            return $handover;
        });
    }

    /** K2: the receiving employee confirms receipt in the app (once). */
    public function acknowledge(Handover $handover, User $user): Handover
    {
        return DB::transaction(function () use ($handover, $user): Handover {
            $locked = Handover::query()->whereKey($handover->id)->lockForUpdate()->firstOrFail();

            if ($user->employee_id !== $locked->received_by_employee_id) {
                throw ValidationException::withMessages(['handover' => __('store.not_receiver')]);
            }

            if ($locked->acknowledged_at !== null) {
                throw ValidationException::withMessages(['handover' => __('store.already_acknowledged')]);
            }

            $locked->forceFill(['acknowledged_at' => now(), 'acknowledged_by_user_id' => $user->id])->save();

            return $locked;
        });
    }

    /** HR closes what remains of an approved / partially handed-over request (K5). */
    public function closeRemaining(ItemRequest $request, string $note): ItemRequest
    {
        return DB::transaction(function () use ($request, $note): ItemRequest {
            $locked = ItemRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, [ItemRequestStatus::Approved, ItemRequestStatus::PartiallyHandedOver], true)) {
                throw ValidationException::withMessages(['item_request' => __('store.request_not_closable')]);
            }

            $locked->forceFill(['status' => ItemRequestStatus::Closed, 'close_note' => $note])->save();

            return $locked;
        });
    }

    /**
     * @param  list<array{item: StoreItem, quantity: string, unit_ids: list<string>, request_line: ItemRequestLine|null, index: int}>  $lines
     */
    private function record(RecipientType $type, string $recipientId, string $receivedBy, array $lines, User $actor, ?string $reason, ?string $notes, ?ItemRequest $request = null, ?string $roomId = null): Handover
    {
        if ($lines === []) {
            throw ValidationException::withMessages(['lines' => __('store.lines_required')]);
        }

        // Security audit G-11 / H-04: nobody hands items (or transfers custody) to THEMSELVES, as the recipient or as the
        // person who receives them for a department.
        $own = $actor->employee_id;

        if ($own !== null && (OwnRecordGuard::same($receivedBy, $own) || ($type === RecipientType::Employee && OwnRecordGuard::same($recipientId, $own)))) {
            throw ValidationException::withMessages(['recipient_id' => __('store.handover_to_self')]);
        }

        $this->ledger->lockItems(array_map(fn (array $l): string => $l['item']->id, $lines));

        // Re-checked here (the service is the one path): the storekeeper, or HR while no active storekeeper exists.
        if (! HandoverAuthority::may($actor)) {
            throw new AuthorizationException;
        }

        $handover = Handover::query()->create([
            'number' => $this->numbers->next('handover', 'HO'),
            'item_request_id' => $request?->id,
            'recipient_type' => $type,
            'recipient_employee_id' => $type === RecipientType::Employee ? $recipientId : null,
            'recipient_department_id' => $type === RecipientType::Department ? $recipientId : null,
            'received_by_employee_id' => $receivedBy,
            'handed_over_by_user_id' => $actor->id,
            'handed_over_at' => $now = now(),
            // Decision K2 (revised 2026-11-25): the custody is the employee's from the moment the storekeeper hands it
            // over; the employee has nothing to confirm, so the record is acknowledged at creation.
            'acknowledged_at' => $now,
            'reason' => $reason,
            'notes' => $notes,
            'room_id' => $roomId,
        ]);

        foreach ($lines as $line) {
            $this->handLine($handover, $line, $actor, $request);
        }

        if (HandoverAuthority::isStandIn($actor)) {
            // H-11: an HR stand-in handover (no active storekeeper) is always audited.
            $this->audit->record(AuditAction::Created, $handover, meta: ['operation' => 'hr_handover_without_storekeeper', 'handover_id' => $handover->id]);
        }

        HandoverRecorded::dispatch($handover->id);

        return $handover->load('lines');
    }

    /** @param  array{item: StoreItem, quantity: string, unit_ids: list<string>, request_line: ItemRequestLine|null, index: int}  $input */
    private function handLine(Handover $handover, array $input, User $actor, ?ItemRequest $request): void
    {
        $item = $input['item'];
        $i = $input['index'];
        $unitIds = array_values(array_unique($input['unit_ids']));

        if ($item->track_serials) {
            if (Decimal::cmp(sprintf('%d', count($unitIds)), $input['quantity']) !== 0) {
                throw ValidationException::withMessages(["lines.{$i}.unit_ids" => __('store.units_count_mismatch')]);
            }

            $parts = array_map(fn (string $unitId): array => ['unit_id' => $unitId, 'quantity' => '1'], $unitIds);
        } else {
            if ($unitIds !== []) {
                throw ValidationException::withMessages(["lines.{$i}.unit_ids" => __('store.units_not_tracked')]);
            }

            $parts = [['unit_id' => null, 'quantity' => $input['quantity']]];
        }

        foreach ($parts as $part) {
            if ($part['unit_id'] !== null && ! StoreItemUnit::query()->whereKey($part['unit_id'])->where('item_id', $item->id)->exists()) {
                throw ValidationException::withMessages(["lines.{$i}.unit_ids" => __('store.unit_not_of_item')]);
            }

            $movement = $this->ledger->post($item, StockMovementType::Handover, $part['quantity'], $actor, array_filter([
                'handover_id' => $handover->id,
                'item_request_id' => $request?->id,
                'unit_id' => $part['unit_id'],
            ], fn (?string $v): bool => $v !== null));

            $line = HandoverLine::query()->create([
                'handover_id' => $handover->id,
                'item_id' => $item->id,
                'unit_id' => $part['unit_id'],
                'quantity' => $part['quantity'],
                'stock_movement_id' => $movement->id,
            ]);

            if ($item->isReturnable()) {
                $line->setRelation('handover', $handover);
                app(CustodyRegistry::class)->open($line);
            }
        }

        $requestLine = $input['request_line'];

        if ($requestLine instanceof ItemRequestLine) {
            $requestLine->forceFill(['quantity_handed_over' => Decimal::add($requestLine->quantity_handed_over, $input['quantity'])])->save();
        }
    }

    private function refreshStatus(ItemRequest $request): void
    {
        $remaining = $request->lines()->get()->contains(fn (ItemRequestLine $line): bool => Decimal::cmp($line->remaining(), '0') > 0);
        $request->forceFill(['status' => $remaining ? ItemRequestStatus::PartiallyHandedOver : ItemRequestStatus::HandedOver])->save();
    }

    /**
     * Who receives: the (active) employee themselves, or for an active department the chosen active member or its
     * (active) manager. Inactive people can never acknowledge (K2), so they are refused.
     */
    private function receiver(RecipientType $type, string $recipientId, ?string $chosen): string
    {
        if ($type === RecipientType::Employee) {
            if (! $this->isActive($recipientId)) {
                throw ValidationException::withMessages(['recipient_id' => __('store.recipient_invalid')]);
            }

            return $recipientId;
        }

        $department = Department::query()->where('is_active', true)->find($recipientId);

        if (! $department instanceof Department) {
            throw ValidationException::withMessages(['recipient_id' => __('store.recipient_invalid')]);
        }

        // A manager who is no longer active (e.g. terminated) is skipped.
        $manager = $department->manager_employee_id !== null && $this->isActive($department->manager_employee_id) ? $department->manager_employee_id : null;

        if ($chosen !== null) {
            $inDepartment = Employee::query()->whereKey($chosen)->where('department_id', $department->id)->where('status', EmployeeStatus::Active)->exists();

            if (! $inDepartment && $chosen !== $manager) {
                throw ValidationException::withMessages(['received_by_employee_id' => __('store.receiver_not_in_department')]);
            }

            return $chosen;
        }

        $default = $manager;

        if ($default === null) {
            throw ValidationException::withMessages(['received_by_employee_id' => __('store.receiver_required')]);
        }

        return $default;
    }

    private function isActive(string $employeeId): bool
    {
        return Employee::query()->whereKey($employeeId)->where('status', EmployeeStatus::Active)->exists();
    }
}
