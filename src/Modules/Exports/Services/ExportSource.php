<?php

declare(strict_types=1);

namespace Modules\Exports\Services;

use Modules\Correspondence\Services\CorrespondenceAccess;
use Modules\Exports\Enums\ExportList;
use Modules\Identity\Models\User;

/** One entry point for "may this user export this list / report now" (request, run, download, catalog). */
final readonly class ExportSource
{
    public function __construct(
        private ListSource $lists,
        private ReportSource $reports,
        private StoreWorkbookSource $workbook,
        private RoomInventorySource $rooms,
        private CorrespondenceAccess $correspondence,
    ) {}

    /**
     * D8: the store workbook additionally needs `store.import` (storekeeper, HR); R10: the room inventory an R11 viewer
     * (a room in scope); X1: the correspondence register HR / the CEO / the Deputy. Re-checked in the job and at download.
     */
    public function mayExport(User $user, ExportList $list): bool
    {
        return $this->lists->mayExport($user, $list) && match ($list) {
            ExportList::StoreWorkbook => $this->workbook->mayExport($user),
            ExportList::RoomInventory => $this->rooms->mayExport($user),
            // X1: the register is for HR, the CEO and the Deputy; assignees see their letters in the app, never export them.
            ExportList::Correspondence => $this->correspondence->readsAll($user),
            default => true,
        };
    }

    /**
     * The identities of the rows the list (or the report's source) gives this user now; null when closed.
     *
     * @param  array<string, mixed>  $filters
     * @return list<string>|null
     */
    public function keys(User $user, ExportList $list, array $filters, string $locale): ?array
    {
        if ($list === ExportList::RoomInventory) {
            return $this->mayExport($user, $list) ? $this->rooms->keys($user, $filters) : null; // the rooms exported
        }

        if ($list->isWorkbook()) {
            return $this->mayExport($user, $list) ? [] : null; // the whole store: the permission is the scope
        }

        return $list->isReport()
            ? $this->reports->keys($user, $list, $filters, $locale)
            : $this->lists->keys($user, $list, $filters, $locale);
    }

    /** Where the row identities of an export file are kept (next to the file, deleted with it). */
    public static function keysPath(string $filePath): string
    {
        return $filePath.'.keys';
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<string>
     */
    public function unknownFilters(User $user, ExportList $list, array $filters): array
    {
        if ($list === ExportList::RoomInventory) {
            return $this->rooms->unknownFilters($filters);
        }

        if ($list->isWorkbook()) {
            return array_values(array_diff(array_map(strval(...), array_keys($filters)), ['page', 'per_page', 'cursor'])); // takes no filters
        }

        return $this->lists->unknownFilters($user, $list, $filters);
    }

    /**
     * The status of the list's own route (or the report's source) for these filters: 200 open, 422 refused filters,
     * anything else closed.
     *
     * @param  array<string, mixed>  $filters
     * @return array{status: int, body: array<mixed>}
     */
    public function probe(User $user, ExportList $list, array $filters): array
    {
        if ($list === ExportList::RoomInventory) {
            return $this->mayExport($user, $list) ? $this->rooms->probe($user, $filters) : ['status' => 403, 'body' => []];
        }

        if ($list->isWorkbook()) {
            return ['status' => $this->mayExport($user, $list) ? 200 : 403, 'body' => []];
        }

        return $list->isReport()
            ? ['status' => $this->reports->probe($user, $list, $filters), 'body' => []]
            : $this->lists->probe($user, $list, $filters);
    }
}
