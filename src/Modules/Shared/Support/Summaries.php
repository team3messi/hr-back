<?php

declare(strict_types=1);

namespace Modules\Shared\Support;

use Illuminate\Support\Facades\Gate;
use Modules\Custody\Models\Room;
use Modules\Custody\Services\RoomAccess;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Store\Models\StoreItem;

/**
 * The small summary objects next to bare ids (owner request "summary objects", 2026-11-24): display fields ONLY, and
 * null for a related record the viewer may not open (never its name):
 *  - user {id, name}: the viewer themself, or an account the viewer may open (GET users/{id}, UserPolicy::view);
 *  - employee {id, name, employee_number}: one the viewer may open (GET employees/{id}, EmployeePolicy::view);
 *  - department {id, name} and store item {id, code, name}: listed for every signed-in user anyway;
 *  - room {id, name}: one the viewer may open (RoomAccess::mayView).
 * The names follow Accept-Language. Callers eager-load the relations (no N+1).
 */
final class Summaries
{
    /** @return array{id: string, name: string}|null */
    public static function user(?User $user, ?User $viewer): ?array
    {
        if ($user === null || $viewer === null) {
            return null;
        }

        if ($user->id !== $viewer->id && ! Gate::forUser($viewer)->allows('view', $user)) {
            return null;
        }

        return ['id' => $user->id, 'name' => $user->relationLoaded('employee') && $user->employee !== null ? $user->employee->translatedName() : $user->name];
    }

    /** @return array{id: string, name: string, employee_number: string}|null */
    public static function employee(?Employee $employee, ?User $viewer, bool $visible = false): ?array
    {
        if ($employee === null || $viewer === null) {
            return null;
        }

        if (! $visible && ! Gate::forUser($viewer)->allows('view', $employee)) {
            return null;
        }

        return ['id' => $employee->id, 'name' => $employee->translatedName(), 'employee_number' => $employee->employee_number];
    }

    /** @return array{id: string, name: string}|null */
    public static function department(?Department $department): ?array
    {
        return $department === null ? null : ['id' => $department->id, 'name' => $department->name];
    }

    /** @return array{id: string, code: string|null, name: string}|null */
    public static function item(?StoreItem $item): ?array
    {
        return $item === null ? null : ['id' => $item->id, 'code' => $item->code, 'name' => $item->name];
    }

    /** @return array{id: string, name: string}|null */
    public static function room(?Room $room, ?User $viewer): ?array
    {
        return $room === null || $viewer === null || ! app(RoomAccess::class)->mayView($viewer, $room) ? null : ['id' => $room->id, 'name' => $room->name];
    }
}
