<?php

declare(strict_types=1);

namespace Modules\Custody\Actions;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Custody\Models\InventoryCount;
use Modules\Custody\Models\Room;
use Modules\Custody\Services\InventoryCountOpener;

/**
 * V38: an `inventory.conduct` holder opens a count now (due today, no schedule): a room's custody (even when empty) or
 * a department's room-less shared custody (422 when there is none). One open count per room / per department's
 * room-less custody: another open one → 409 `count_already_open`. The count is then filled and submitted as usual.
 */
final readonly class OpenInventoryCount
{
    public function __construct(private InventoryCountOpener $opener) {}

    public function handle(?string $roomId, ?string $departmentId): InventoryCount
    {
        if ($roomId !== null) {
            $departmentId = Room::query()->whereKey($roomId)->value('department_id');
        }

        $departmentId = is_string($departmentId) ? $departmentId : '';

        return DB::transaction(function () use ($departmentId, $roomId): InventoryCount {
            if ($this->opener->hasOpen($departmentId, $roomId)) {
                $this->alreadyOpen();
            }

            $records = $this->opener->records($departmentId, $roomId);

            if ($roomId === null && $records->isEmpty()) {
                throw ValidationException::withMessages(['department_id' => __('custody.nothing_to_count')]);
            }

            try {
                return $this->opener->open($departmentId, $roomId, now()->toDateString(), null, $records);
            } catch (UniqueConstraintViolationException) {
                $this->alreadyOpen(); // opened concurrently
            }
        });
    }

    private function alreadyOpen(): never
    {
        throw new HttpResponseException(response()->json(['message' => __('custody.count_already_open'), 'code' => 'count_already_open'], 409));
    }
}
