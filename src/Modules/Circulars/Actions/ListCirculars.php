<?php

declare(strict_types=1);

namespace Modules\Circulars\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Modules\Circulars\Models\Circular;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;

/**
 * Circulars, newest first: box=received (mine, with my read / acknowledgment state), sent (I authored), all
 * (circulars.view_all). Withdrawn circulars stay listed, flagged.
 */
final class ListCirculars
{
    /** @return LengthAwarePaginator<int, Circular> */
    public function handle(User $user, string $box, bool $pendingAckOnly, int $perPage): LengthAwarePaginator
    {
        // The viewer's own recipient row on every box: `my_receipt` and the F3 `acknowledge` flag without a query per row.
        $query = Circular::query()->with(['author.employee', 'department', 'recipients' => fn ($r) => $r->where('employee_id', $user->employee_id)]);

        if ($box === 'sent') {
            $query->where('author_user_id', $user->id);
        } elseif ($box === 'all' && $user->can(Permission::CircularsViewAll->value)) {
            // everything
        } else {
            $query->whereHas('recipients', fn (Builder $r) => $r->where('employee_id', $user->employee_id)
                ->when($pendingAckOnly, fn (Builder $p) => $p->whereNull('acknowledged_at')))
                ->when($pendingAckOnly, fn (Builder $q) => $q->where('requires_acknowledgment', true)->whereNull('withdrawn_at'));
        }

        return $query->orderByDesc('published_at')->orderByDesc('id')->paginate($perPage);
    }
}
