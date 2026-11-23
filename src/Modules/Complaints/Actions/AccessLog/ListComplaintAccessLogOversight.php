<?php

declare(strict_types=1);

namespace Modules\Complaints\Actions\AccessLog;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Modules\Complaints\Contracts\ComplaintVisibility;
use Modules\Complaints\Enums\ComplaintAccessAction;
use Modules\Complaints\Models\Complaint;
use Modules\Complaints\Models\ComplaintAccessLog;
use Modules\Complaints\Services\ComplaintReference;
use Modules\Identity\Models\User;

/**
 * The Deputy CEO's oversight (V15): access-log entries of every complaint (metadata only), newest first, optionally
 * filtered by complaint reference, date range and displayed action (never by user, V23; no totals: owner decision #2);
 * never of a complaint where the
 * reader is an accused party.
 */
final readonly class ListComplaintAccessLogOversight
{
    public function __construct(
        private ComplaintVisibility $visibility,
        private ComplaintReference $references,
    ) {}

    /**
     * B1-3: `from` / `to` (Y-m-d, inclusive) on occurred_at; `action` on the action AS DISPLAYED to the reader (the
     * resource shows `viewed` / `updated` for complaints the reader does not handle), so a real action never isolates
     * a masked entry.
     *
     * @return LengthAwarePaginator<int, ComplaintAccessLog>
     */
    public function handle(User $reader, ?string $complaintRef, int $perPage, ?CarbonImmutable $from = null, ?CarbonImmutable $to = null, ?string $action = null): LengthAwarePaginator
    {
        // An unknown reference filters to nothing, exactly like a real one with no entries the reader may see.
        $complaintId = $complaintRef === null ? null : ($this->references->resolve($complaintRef) ?? '');

        return $this->visible($reader)
            ->with('user')
            ->when($complaintId !== null, fn ($q) => $complaintId === '' ? $q->whereRaw('false') : $q->where('complaint_id', $complaintId))
            ->when($from !== null, fn ($q) => $q->where('occurred_at', '>=', $from?->startOfDay()))
            ->when($to !== null, fn ($q) => $q->where('occurred_at', '<', $to?->addDay()->startOfDay()))
            ->when($action !== null, fn ($q) => $this->displayed($q, $reader, (string) $action))
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    /**
     * Every entry the reader's oversight may show (B1-4: the summary counts exactly these): never one of a complaint
     * where the reader is a party.
     *
     * @return Builder<ComplaintAccessLog>
     */
    public function visible(User $reader): Builder
    {
        return ComplaintAccessLog::query()
            // Delegation entries (G-19) belong to no complaint: kept (NOT IN would drop their NULL complaint_id).
            ->where(fn ($q) => $q->whereNull('complaint_id')->orWhereNotIn('complaint_id', $this->visibility->partyComplaintIds($reader)));
    }

    /**
     * Entries whose DISPLAYED action is $action: unmasked entries (no complaint, or one the reader currently handles,
     * as ResolveAccessLogMasking) by their own action; masked ones by their generic category.
     *
     * @param  Builder<ComplaintAccessLog>  $query
     * @return Builder<ComplaintAccessLog>
     */
    private function displayed(Builder $query, User $reader, string $action): Builder
    {
        $handled = $this->visibility->handledBy(Complaint::query(), $reader)->select('complaints.id');
        $masked = array_values(array_map(
            fn (ComplaintAccessAction $a): string => $a->value,
            array_filter(ComplaintAccessAction::cases(), fn (ComplaintAccessAction $a): bool => ! $a->isDelegation() && $a->oversightCategory() === $action),
        ));

        return $query->where(fn (Builder $q) => $q
            ->where(fn (Builder $open) => $open
                ->where('action', $action)
                ->where(fn (Builder $own) => $own->whereNull('complaint_id')->orWhereIn('complaint_id', $handled)))
            ->orWhere(fn (Builder $hidden) => $hidden
                ->whereIn('action', $masked === [] ? [''] : $masked)
                ->whereNotNull('complaint_id')
                ->whereNotIn('complaint_id', $handled)));
    }
}
