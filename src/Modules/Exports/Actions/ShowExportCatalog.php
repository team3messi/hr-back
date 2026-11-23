<?php

declare(strict_types=1);

namespace Modules\Exports\Actions;

use Modules\Exports\Enums\ExportFormat;
use Modules\Exports\Enums\ExportList;
use Modules\Exports\Services\ExportSource;
use Modules\Identity\Models\User;

/**
 * GET exports/catalog: the lists and reports this viewer may export. A list without a record filter is offered when
 * its own route answers this viewer (200); a list of one record (an employee's custody, a circular's recipients) is
 * offered to every account with an employee record, and checked against that record when it is requested.
 */
final readonly class ShowExportCatalog
{
    public function __construct(private ExportSource $source) {}

    /** @return list<array{key: string, kind: 'report'|'list'|'workbook', name: string, formats: list<string>, required_filters: list<string>}> */
    public function handle(User $viewer): array
    {
        $items = [];

        foreach (ExportList::cases() as $list) {
            if (! $this->source->mayExport($viewer, $list)) {
                continue;
            }

            $probe = $list->catalogProbe();

            if ($probe !== null && $this->source->probe($viewer, $list, $probe)['status'] !== 200) {
                continue;
            }

            $name = __('exports.lists.'.$list->value);
            $items[] = [
                'key' => $list->value,
                'kind' => $list->isWorkbook() ? 'workbook' : ($list->isReport() ? 'report' : 'list'),
                'name' => is_string($name) ? $name : $list->value,
                'formats' => array_map(fn (ExportFormat $f): string => $f->value, $list->formats()),
                'required_filters' => $list->requiredFilters(),
            ];
        }

        return $items;
    }
}
