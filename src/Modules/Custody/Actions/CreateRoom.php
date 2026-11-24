<?php

declare(strict_types=1);

namespace Modules\Custody\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Custody\Models\Room;
use Modules\Custody\Services\RoomRules;
use Modules\Shared\Services\OwnRecordGuard;

/** R1: HR creates a room (audited through the model). */
final readonly class CreateRoom
{
    public function __construct(private RoomRules $rules) {}

    /** @param  array<string, mixed>  $data validated */
    public function handle(array $data): Room
    {
        $department = OwnRecordGuard::canonical(is_string($data['department_id'] ?? null) ? $data['department_id'] : '');
        $responsible = is_string($data['responsible_employee_id'] ?? null) ? OwnRecordGuard::canonical($data['responsible_employee_id']) : null;
        $general = (bool) ($data['general'] ?? false);

        $this->rules->check($department, $general, $responsible);

        // refresh(): the database defaults (is_active = true when not sent) belong in the answer.
        return DB::transaction(fn (): Room => Room::query()->create([
            ...$data,
            'department_id' => $department,
            'general' => $general,
            'responsible_employee_id' => $responsible,
        ])->refresh());
    }
}
