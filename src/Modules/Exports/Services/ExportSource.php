<?php

declare(strict_types=1);

namespace Modules\Exports\Services;

use Modules\Exports\Enums\ExportList;
use Modules\Identity\Models\User;

/** One entry point for "may this user export this list / report now" (request, run, download, catalog). */
final readonly class ExportSource
{
    public function __construct(private ListSource $lists, private ReportSource $reports) {}

    public function mayExport(User $user, ExportList $list): bool
    {
        return $this->lists->mayExport($user, $list);
    }

    /**
     * The identities of the rows the list (or the report's source) gives this user now; null when closed.
     *
     * @param  array<string, mixed>  $filters
     * @return list<string>|null
     */
    public function keys(User $user, ExportList $list, array $filters, string $locale): ?array
    {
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
        return $list->isReport()
            ? ['status' => $this->reports->probe($user, $list, $filters), 'body' => []]
            : $this->lists->probe($user, $list, $filters);
    }
}
