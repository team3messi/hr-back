<?php

declare(strict_types=1);

namespace Modules\Letters\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Letters\Enums\ThankYouStatus;
use Modules\Letters\Models\ThankYouLetter;
use Modules\Letters\Policies\LetterAccess;

/**
 * Thank-you letters, newest first. Staff (drafters, the CEO, HR): all, filterable (never their own unissued ones).
 * The Deputy CEO: letters to the CEO (they approve those, V10). Everyone else: their own issued letters plus (as a department
 * manager) the issued letters of their subtree, the latter shown as title + date only.
 */
final readonly class ListThankYouLetters
{
    public function __construct(private LetterAccess $access) {}

    /** @return LengthAwarePaginator<int, ThankYouLetter> */
    public function handle(User $user, ?string $employeeId, ?ThankYouStatus $status, int $perPage): LengthAwarePaginator
    {
        $query = ThankYouLetter::query()->with(['employee', 'attachments']);

        $own = $user->employee_id;

        if ($this->access->thankYouStaff($user)) {
            // Staff see everything, except their own letters before issue (they're never drafted for oneself anyway).
            if ($own !== null) {
                $query->where(fn (Builder $q) => $q->where('employee_id', '!=', $own)->orWhere('status', ThankYouStatus::Issued));
            }
        } else {
            $subtree = $user->employee?->managedDepartmentSubtreeIds() ?? [];
            $deputySeesCeoLetters = $user->is_active && $user->hasRole(Role::DeputyCeo->value);

            $query->where(fn (Builder $visible) => $visible
                ->where(fn (Builder $issued) => $issued->where('status', ThankYouStatus::Issued)->where(fn (Builder $mine) => $mine
                    ->where('employee_id', $own)
                    ->orWhereHas('employee', fn (Builder $employee) => $employee->whereIn('department_id', $subtree))))
                // The Deputy CEO approves letters to the CEO (V10): every status of those.
                ->when($deputySeesCeoLetters, fn (Builder $q) => $q->orWhereHas('employee.user.roles', fn (Builder $roles) => $roles->where('name', Role::Ceo->value))));
        }

        return $query
            ->when($employeeId !== null, fn (Builder $q) => $q->where('employee_id', $employeeId))
            ->when($status !== null, fn (Builder $q) => $q->where('status', $status))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }
}
