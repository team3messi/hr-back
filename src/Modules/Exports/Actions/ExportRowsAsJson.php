<?php

declare(strict_types=1);

namespace Modules\Exports\Actions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Modules\Exports\Enums\ExportFormat;
use Modules\Exports\Enums\ExportList;
use Modules\Exports\Exceptions\JsonRowLimitExceeded;
use Modules\Exports\Services\CellValue;
use Modules\Exports\Services\ColumnLabels;
use Modules\Exports\Services\ExportTable;
use Modules\Exports\Services\ListSource;
use Modules\Exports\Services\ReportSource;
use Modules\Exports\Services\RowFlattener;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;

/**
 * V31: a list (or report) export as JSON, answered at once: the frontend builds the Excel / CSV file itself. Exactly
 * the queued export's checks (mayExport, format, filters, the list's own answer as the requester) and throttle; the
 * same rows and columns (in the same order) the xlsx file holds, every page, no pagination. Values are RAW (no
 * formula escaping: the frontend escapes = + - @ TAB CR). More than config('hr.exports.json_max_rows') rows → 422 on
 * `filters` (narrow them), nothing returned; that refusal still uses its rate-limit slot (V31 amendment). One `export.requested` audit row per success (list, format json,
 * filters, row_count; never a value); none for a refused request. No export row, no file. The store workbook and the
 * room inventory stay on the queued path (their formats exclude json → 422).
 *
 * `columns` names every cell position: `{key, label}` in the row order, the label in the request's language (the
 * xlsx header row's titles, ColumnLabels). An empty result has no columns.
 */
final readonly class ExportRowsAsJson
{
    public function __construct(
        private RequestExport $requests,
        private ListSource $lists,
        private ReportSource $reports,
        private RowFlattener $flattener,
        private ColumnLabels $labels,
        private AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array{columns: list<array{key: string, label: string}>, rows: list<list<string|int|float|bool|null>>}
     */
    public function handle(User $user, ExportList $list, array $filters): array
    {
        // The store workbook and the room inventory are documents built by the backend: never JSON, whoever asks.
        if (! in_array(ExportFormat::Json, $list->formats(), true)) {
            throw ValidationException::withMessages(['format' => __('exports.json_not_available')]);
        }

        $filters = $this->requests->check($user, $list, ExportFormat::Json, $filters);

        // V31 amendment (owner, 2026-11-24): an over-limit request COUNTS against the rate limit. throttled() gives the
        // slot back for any exception thrown inside it, so the row-limit refusal is returned out of it and thrown here.
        $result = $this->requests->throttled($user, function () use ($user, $list, $filters): array|JsonRowLimitExceeded {
            $this->requests->probe($user, $list, $filters);

            try {
                $table = $this->rows($user, $list, $filters, self::maxRows());
            } catch (JsonRowLimitExceeded $tooMany) {
                return $tooMany; // nothing audited; the slot stays used
            }

            $this->audit->record(AuditAction::ExportRequested, null, meta: [
                'list' => $list->value,
                'format' => ExportFormat::Json->value,
                'filters' => $filters,
                'row_count' => count($table['rows']),
            ], actorUserId: $user->id);

            return $table;
        });

        if ($result instanceof JsonRowLimitExceeded) {
            throw $result;
        }

        return $result;
    }

    public static function maxRows(): int
    {
        return max(1, (int) config('hr.exports.json_max_rows', 10000));
    }

    /**
     * Every row, flattened like the xlsx export, as a list of cells in the export's column order, with those columns.
     *
     * @param  array<string, mixed>  $filters
     * @return array{columns: list<array{key: string, label: string}>, rows: list<list<string|int|float|bool|null>>}
     */
    private function rows(User $user, ExportList $list, array $filters, int $max): array
    {
        $locale = app()->getLocale();
        $table = new ExportTable;

        try {
            foreach ($this->pages($user, $list, $filters, $locale, $max) as $page) {
                if ($page['status'] === 422) {
                    throw ValidationException::withMessages($this->requests->filterErrors([]));
                }

                if ($page['status'] !== 200) {
                    throw new AuthorizationException(__('exports.forbidden'));
                }

                if ($page['total'] !== null && $page['total'] > $max) {
                    throw self::tooMany($max);
                }

                foreach ($page['rows'] as $row) {
                    foreach ($this->flattener->flatten($row) as $flat) {
                        $table->add($flat);
                    }
                }

                if ($table->count() > $max) {
                    throw self::tooMany($max);
                }
            }

            $columns = $table->columns();
            $rows = [];

            foreach ($table->rows() as $row) {
                $rows[] = array_map(fn (string $column): string|int|float|bool|null => self::scalar($row[$column] ?? null), $columns);
            }

            $labels = $this->labels->for($columns, $locale);

            return [
                'columns' => array_map(fn (string $column): array => ['key' => $column, 'label' => $labels[$column] ?? $column], $columns),
                'rows' => $rows,
            ];
        } finally {
            $table->discard();
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return iterable<array{status: int, rows: list<array<mixed>>, total: int|null}>
     */
    private function pages(User $user, ExportList $list, array $filters, string $locale, int $max): iterable
    {
        if (! $list->isReport()) {
            return $this->lists->pages($user, $list, $filters, $locale);
        }

        $report = $this->reports->build($user, $list, $filters, $locale, $max);

        return [['status' => $report['status'], 'rows' => $report['rows'], 'total' => $report['overflow'] ? $max + 1 : null]];
    }

    /**
     * A cell as the xlsx export types it, without its formula escaping: a decimal sent as a string ("1500.00") is a
     * number there, so it is a number here too; every other value is returned as the list sent it.
     */
    private static function scalar(mixed $value): string|int|float|bool|null
    {
        if (is_string($value) && CellValue::of($value)->kind === 'number') {
            return (float) $value;
        }

        return is_string($value) || is_int($value) || is_float($value) || is_bool($value) ? $value : null;
    }

    private static function tooMany(int $max): JsonRowLimitExceeded
    {
        return JsonRowLimitExceeded::withMessages(['filters' => __('exports.json_too_many_rows', ['max' => number_format($max)])]);
    }
}
