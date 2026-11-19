<?php

declare(strict_types=1);

namespace Modules\Shared\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Modules\Shared\Models\AuditLog;

/** Audit entries, newest first, with optional filters. */
final class ListAuditLogs
{
    /**
     * @param  array{actor_user_id?: string|null, action?: string|null, subject_type?: string|null, subject_id?: string|null, from?: Carbon|null, to?: Carbon|null}  $filters
     * @return LengthAwarePaginator<int, AuditLog>
     */
    public function handle(array $filters, int $perPage): LengthAwarePaginator
    {
        return AuditLog::query()
            ->with('actor')
            // Defense in depth (Phase 5): complaint entries never appear here, even if one were written.
            ->where(fn (Builder $q) => $q->whereNull('subject_type')->orWhere('subject_type', 'not like', 'complaint%'))
            ->when($filters['actor_user_id'] ?? null, fn (Builder $q, string $id) => $q->where('actor_user_id', $id))
            ->when($filters['action'] ?? null, fn (Builder $q, string $action) => $q->where('action', $action))
            ->when($filters['subject_type'] ?? null, fn (Builder $q, string $type) => $q->where('subject_type', $type))
            ->when($filters['subject_id'] ?? null, fn (Builder $q, string $id) => $q->where('subject_id', $id))
            ->when($filters['from'] ?? null, fn (Builder $q, Carbon $from) => $q->where('occurred_at', '>=', $from))
            ->when($filters['to'] ?? null, fn (Builder $q, Carbon $to) => $q->where('occurred_at', '<=', $to))
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }
}
