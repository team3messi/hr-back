<?php

declare(strict_types=1);

namespace Modules\Custody\Actions;

use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Modules\Custody\Enums\CountStatus;
use Modules\Custody\Events\RoomCountDifferencesFound;
use Modules\Custody\Models\InventoryCount;
use Modules\Custody\Services\RoomCountDifferences;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;

/**
 * Submits an OPEN count; every line must have a counted quantity (K7). V38: the count is then final (`completed`);
 * nothing is applied to custody or stock.
 *
 * R6: a room count is the room's responsible's electronic signature: their password is re-checked (a wrong one is a 422
 * and signs nothing; 5 wrong tries a minute → 429), then signed_by / signed_at are recorded with the submit.
 * V38: for BOTH kinds (room and department), the differences from the records (quantity or condition) are recorded:
 * `has_differences` is set at submit, the lines keep expected / counted, and HR (inventory.manage, never the counter) is
 * notified after the commit. Differences are only reported: nothing is changed.
 */
final readonly class SubmitInventoryCount
{
    public const int PASSWORD_TRIES_PER_MINUTE = 5;

    public function __construct(private RoomCountDifferences $differences, private AuditLogger $audit) {}

    public function handle(InventoryCount $count, User $counter, ?string $notes, ?string $password = null): InventoryCount
    {
        if ($count->room_id !== null) {
            $this->checkPassword($counter, $password);
        }

        return DB::transaction(function () use ($count, $counter, $notes): InventoryCount {
            $locked = InventoryCount::query()->lockForUpdate()->findOrFail($count->id);

            if ($locked->status !== CountStatus::Open) {
                throw ValidationException::withMessages(['count' => __('custody.count_not_open')]);
            }

            if ($locked->lines()->whereNull('counted_quantity')->exists()) {
                throw ValidationException::withMessages(['lines' => __('custody.count_incomplete')]);
            }

            $now = now();
            $differs = $this->differences->any($locked);
            $locked->update([
                'has_differences' => $differs,
                'status' => CountStatus::Completed, // V38: final, nothing is reviewed or applied
                'counted_by_employee_id' => $counter->employee_id,
                'submitted_at' => $now,
                'notes' => $notes,
                ...($locked->room_id !== null ? ['signed_by_employee_id' => $counter->employee_id, 'signed_at' => $now] : []),
            ]);

            if ($locked->room_id !== null) {
                $this->audit->record(AuditAction::Updated, $locked, meta: ['operation' => 'room_count_signed', 'differences' => $differs], actorUserId: $counter->id);
            }

            if ($differs) {
                $countId = $locked->id;
                DB::afterCommit(fn () => RoomCountDifferencesFound::dispatch($countId));
            }

            return $locked->load('lines.record');
        });
    }

    private function checkPassword(User $counter, ?string $password): void
    {
        $key = 'room-count-sign:'.$counter->id;

        if (RateLimiter::tooManyAttempts($key, self::PASSWORD_TRIES_PER_MINUTE)) {
            throw new ThrottleRequestsException(__('custody.room_counts.sign_too_many'), null, ['Retry-After' => (string) RateLimiter::availableIn($key)]);
        }

        if ($password === null || ! Hash::check($password, $counter->getAuthPassword())) {
            RateLimiter::hit($key, 60);

            throw ValidationException::withMessages(['password' => __('validation.current_password')]);
        }

        RateLimiter::clear($key);
    }
}
