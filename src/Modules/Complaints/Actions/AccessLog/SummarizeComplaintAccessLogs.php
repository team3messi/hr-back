<?php

declare(strict_types=1);

namespace Modules\Complaints\Actions\AccessLog;

use Carbon\CarbonImmutable;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Modules\Complaints\Services\ComplaintReference;
use Modules\Identity\Models\User;
use stdClass;

/**
 * B1-4: the Deputy CEO's oversight per complaint: for every opaque reference its oversight list shows, how many entries
 * and when the last one happened. Counted over exactly the entries of that list (never a complaint where the reader is a
 * party); no complaint data, no person and no per-user total (V23). Delegation entries belong to no complaint: not here.
 * Most recently accessed first.
 */
final readonly class SummarizeComplaintAccessLogs
{
    public function __construct(
        private ListComplaintAccessLogOversight $oversight,
        private ComplaintReference $references,
    ) {}

    /** @return LengthAwarePaginator<int, array{complaint_ref: string, entry_count: int, last_access_at: string}> */
    public function handle(User $reader, int $perPage, int $page): LengthAwarePaginator
    {
        // One row per complaint (a small set). Ordered in PHP: ties on the last access are broken by the opaque reference,
        // never by the complaint id (a UUIDv7 would reveal the filing order).
        $rows = $this->oversight->visible($reader)->toBase()
            ->whereNotNull('complaint_id')
            ->groupBy('complaint_id')
            ->selectRaw('complaint_id, count(*) as entry_count, max(occurred_at) as last_access_at')
            ->get()
            ->map(function (stdClass $row): array {
                $last = CarbonImmutable::parse((string) $row->last_access_at);

                return [
                    'at' => $last->getTimestampMs(),
                    'row' => [
                        'complaint_ref' => $this->references->of((string) $row->complaint_id),
                        'entry_count' => (int) $row->entry_count,
                        'last_access_at' => $last->toIso8601String(),
                    ],
                ];
            })
            ->sort(fn (array $a, array $b): int => [$b['at'], $a['row']['complaint_ref']] <=> [$a['at'], $b['row']['complaint_ref']])
            ->pluck('row')
            ->values();

        return new LengthAwarePaginator($rows->forPage($page, $perPage)->values(), $rows->count(), $perPage, $page, [
            'path' => Paginator::resolveCurrentPath(),
            'pageName' => 'page',
        ]);
    }
}
