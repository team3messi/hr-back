<?php

declare(strict_types=1);

/*
 * Shared support for the rooms specs (docs/the rooms decisions, FULL tier, security review, 2026-11-23). Not a test file.
 * Every name / rule the plan leaves open is fixed HERE (the security review's picks, sent to the project); adjust only this file.
 *
 * PICKED CONTRACT (confirmed 2026-11-23; "own department" = the exact managed department, not the subtree):
 * - POST rooms {department_id, name_ar, name_en?, code?, general?, responsible_employee_id?} → 201 {data.id}: HR only;
 * PATCH rooms/{id}: HR any field; a department head ONLY `responsible_employee_id` of its own department's rooms
 * (other keys ignored or refused, never applied); GET rooms/{id} → data {id, department_id, name_ar, general,
 * responsible: {id, name} | null}.
 * - GET rooms → the rooms the viewer may open (an employee with no room access → 403 or an empty list).
 * - GET rooms/{id}/custody → data {lines: [custody rows with room_id, condition, serial], personal: [...]}.
 * - POST rooms/{id}/registrations {lines: [{item_id? | item_name?, quantity, condition, serial?, notes?}]} → 201 {data.id
 * = the handover}: HR only (the store import's rooms template also registers, RM-R10).
 * - POST custody/{id}/split {condition, quantity}: HR and the storekeeper.
 * - POST custody/{id}/transfer {room_id} moves department custody between rooms (existing transfer rights).
 * - POST inventory-schedules {room_id, …}; POST inventory-counts/{id}/submit {password} = the electronic signature, by the
 * room's responsible only; GET inventory-counts/{id}/pdf-link and …/docx-link → {url, expires_at} (5-minute signed).
 * - PUT inventory-counts/{id}/lines: a room line may split its counted quantity by condition:
 * lines.*.conditions = [{condition: new|used|damaged, quantity}] (2–10 entries) summing to counted_quantity, room counts
 * only (CONFIRMED).
 * - PATCH employees/{id} {room_id}: HR.
 * - the store import with `template=rooms`; Exports list key `room_inventory`.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;

require_once dirname(__DIR__, 2).'/Feature/Custody/CustodyFixtures.php';
require_once dirname(__DIR__, 2).'/Feature/Store/StoreHelpers.php'; // stStock()

if (! function_exists('rmWorld')) {
    /**
     * custodyWorld (gm ⊃ it [manager], ops; employee + colleague in IT; admin + hr (HR) in ops; deputy; storekeeper)
     * + an HR department (is_admin_hr) for general rooms, an OPS head, the CEO, the system admin.
     */
    function rmWorld(): stdClass
    {
        $w = custodyWorld();
        $w->hrd = Department::factory()->create(['name_ar' => 'الموارد البشرية']);
        $w->hrd->forceFill(['is_admin_hr' => true])->save();
        $w->opsHead = managerUserOf($w->ops);
        $w->opsHead->employee->update(['department_id' => $w->ops->id]);
        $w->opsWorker = moveUserToDepartment(userWithRoleList(), $w->ops);
        $w->ceo = moveUserToDepartment(userWithRoleList(Role::Ceo), $w->gm);
        $w->sysadmin = tap(User::factory()->create())->assignRole(Role::SystemAdmin->value);

        return $w;
    }

    function rmAs(User $u): void
    {
        app('auth')->forgetGuards();
        Sanctum::actingAs($u->fresh());
    }

    function rmCall(User $u, string $method, string $uri, array $body = []): TestResponse
    {
        rmAs($u);
        DB::beginTransaction();
        try {
            $r = test()->json($method, $uri, $body);
            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        return $r;
    }

    /** HR creates a room and returns its id. */
    function rmRoom(User $hr, Department $department, array $extra = []): string
    {
        $r = rmCall($hr, 'POST', '/api/v1/rooms', ['department_id' => $department->id, 'name_ar' => 'غرفة '.random_int(100, 999), ...$extra]);
        expect($r->status())->toBe(201, 'ROOMS: POST rooms answered '.$r->status().' '.mb_substr((string) $r->getContent(), 0, 300));

        return (string) $r->json('data.id');
    }

    /** HR registers lines in a room (registration handover, RM-R4-2); returns the response. */
    function rmRegister(User $u, string $roomId, array $lines): TestResponse
    {
        return rmCall($u, 'POST', "/api/v1/rooms/{$roomId}/registrations", ['lines' => $lines]);
    }

    /** @return list<object> the open custody records of a room */
    function rmRoomRecords(string $roomId): array
    {
        return DB::table('custody_records')->where('room_id', $roomId)->where('status', 'open')->orderBy('created_at')->get()->all();
    }
}
