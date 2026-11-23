<?php

declare(strict_types=1);

namespace Modules\Exports\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Modules\Custody\Enums\CustodyCondition;
use Modules\Custody\Enums\CustodyStatus;
use Modules\Custody\Models\CustodyRecord;
use Modules\Custody\Models\Room;
use Modules\Custody\Services\RoomAccess;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;

/**
 * ROOMS_PLAN R10 / §5: `room_inventory`, the rooms' contents in the paper form's layout ("استمارة جرد محتويات الغرفة"),
 * ONE SHEET PER ROOM, re-importable through the rooms import template. Who: the R11 viewers (HR, the storekeeper, a
 * department head for its rooms, a room's responsible), each within RoomAccess::scope; the filters room_id /
 * department_id only narrow that scope (a filter outside it → 422, never another room). Words are the form's (Arabic).
 */
final readonly class RoomInventorySource
{
    public const string TITLE = 'استمارة جرد محتويات الغرفة';

    public const string ROOM_LABEL = 'اسم الغرفة / او القسم :';

    public const string DATE_LABEL = 'تاريخ الجرد:';

    public const string RESPONSIBLE_LABEL = 'اسم مسؤول الغرفة :';

    /** @var list<string> */
    public const array HEADERS = ['ت', 'اسم المادة أو الغرض', 'العدد', 'الحالة', 'الرقم التسلسلي', 'ملاحظات'];

    /** @var list<string> */
    public const array FILTERS = ['room_id', 'department_id'];

    private const array CONDITIONS = ['new' => 'جديد', 'used' => 'مستعمل', 'damaged' => 'تالف'];

    public function __construct(private RoomAccess $access) {}

    /** An R11 viewer: at least one room in scope. */
    public function mayExport(User $user): bool
    {
        return $user->is_active && $this->scoped($user)->exists();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<string>
     */
    public function unknownFilters(array $filters): array
    {
        return array_values(array_diff(array_map(strval(...), array_keys($filters)), [...self::FILTERS, 'page', 'per_page', 'cursor']));
    }

    /**
     * 200 open; 422 a malformed filter or one outside the viewer's rooms (never another room); 403 closed.
     *
     * @param  array<string, mixed>  $filters
     * @return array{status: int, body: array<mixed>}
     */
    public function probe(User $user, array $filters): array
    {
        if (! $this->mayExport($user)) {
            return ['status' => 403, 'body' => []];
        }

        $errors = [];

        foreach (self::FILTERS as $key) {
            if (! array_key_exists($key, $filters)) {
                continue;
            }

            $value = $filters[$key];

            if (! is_string($value) || ! Str::isUuid($value) || ! $this->filtered($user, [$key => $value])->exists()) {
                $errors[$key] = [__('exports.invalid_filters')];
            }
        }

        return $errors === [] ? ['status' => 200, 'body' => []] : ['status' => 422, 'body' => ['errors' => $errors]];
    }

    /**
     * The rooms this export gives the viewer now (re-checked at download); null when closed.
     *
     * @param  array<string, mixed>  $filters
     * @return list<string>|null
     */
    public function keys(User $user, array $filters): ?array
    {
        if ($this->probe($user, $filters)['status'] !== 200) {
            return null;
        }

        return array_values($this->filtered($user, $filters)->pluck('id')->map(fn (mixed $id): string => is_string($id) ? $id : '')->filter()->all());
    }

    /**
     * One sheet per room (sheet name → rows), in the form's layout; null when the rooms hold more than $max lines.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, list<array<int, string|int|float|null>>>|null
     */
    public function build(User $user, array $filters, int $max): ?array
    {
        $rooms = $this->filtered($user, $filters)->orderBy('name_ar')->orderBy('id')->get();
        $records = CustodyRecord::query()->with('item')
            ->whereIn('room_id', $rooms->pluck('id'))
            ->where('status', CustodyStatus::Open)
            ->orderBy('opened_at')->orderBy('id')
            ->get()->groupBy('room_id');

        if ($records->flatten()->count() > $max) {
            return null;
        }

        $sheets = [];
        $today = now()->toDateString();

        foreach ($rooms as $room) {
            $rows = [[self::TITLE], [self::ROOM_LABEL, $room->name_ar], [self::DATE_LABEL, $today], self::HEADERS];
            $n = 0;

            foreach ($records->get($room->id, collect()) as $record) {
                if (! $record instanceof CustodyRecord) {
                    continue;
                }

                $rows[] = [
                    ++$n,
                    $record->item->name_ar,
                    self::number($record->quantity),
                    $record->condition instanceof CustodyCondition ? self::CONDITIONS[$record->condition->value] : null,
                    $record->serial,
                    $record->notes,
                ];
            }

            $rows[] = [self::RESPONSIBLE_LABEL, $this->responsibleName($room)];
            $sheets[$this->sheetName($room, array_keys($sheets))] = $rows;
        }

        return $sheets;
    }

    /** @return Builder<Room> the rooms the viewer may open (R11), active only */
    private function scoped(User $user): Builder
    {
        return $this->access->scope(Room::query()->where('is_active', true), $user);
    }

    /**
     * Scope FIRST, then the filters (they only narrow).
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<Room>
     */
    private function filtered(User $user, array $filters): Builder
    {
        $query = $this->scoped($user);

        foreach (['room_id' => 'id', 'department_id' => 'department_id'] as $key => $column) {
            if (isset($filters[$key]) && is_string($filters[$key]) && Str::isUuid($filters[$key])) {
                $query->where($column, strtolower($filters[$key]));
            }
        }

        return $query;
    }

    private function responsibleName(Room $room): ?string
    {
        $id = $room->responsibleEmployeeId();

        return $id === null ? null : Employee::query()->whereKey($id)->value('full_name_ar');
    }

    /** @param  list<string>  $used  Excel sheet names: ≤ 31 characters, none of []:*?/\, unique. */
    private function sheetName(Room $room, array $used): string
    {
        $base = mb_substr(trim((string) preg_replace('/[\[\]:*?\/\\\\]+/u', ' ', $room->name_ar)), 0, 28);
        $base = $base === '' ? 'غرفة' : $base;
        $name = $base;
        $i = 2;

        while (in_array($name, $used, true)) {
            $name = mb_substr($base, 0, 26).' '.$i++;
        }

        return $name;
    }

    private static function number(string $quantity): int|float
    {
        return str_ends_with($quantity, '.000') ? (int) $quantity : (float) $quantity;
    }
}
