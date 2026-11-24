<?php

declare(strict_types=1);

namespace Modules\HrImports\Services;

use DateInterval;
use DateTimeImmutable;
use Generator;
use Illuminate\Validation\ValidationException;
use Modules\HrImports\Enums\HrImportKind;
use Modules\Store\Services\Import\ImportText;
use Modules\Store\Services\Import\WorkbookParser;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\ErrorCell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Options;
use OpenSpout\Reader\XLSX\Reader;
use Throwable;

/**
 * Reads an HR import workbook with the store import's file rules (WorkbookParser::assertWorkbook: an .xlsx by CONTENT,
 * no macros, a bounded unpacked size): the kind's sheet by NAME, the columns by HEADER (ImportText::key), cell VALUES
 * only. A formula imports its cached value; a formula without one (or an error cell) is listed in `_formula`, so the
 * row becomes an error. Nothing in the file is ever evaluated.
 */
final readonly class HrWorkbookReader
{
    public function __construct(private WorkbookParser $workbook) {}

    /** 422 on `file` unless the file is an OOXML spreadsheet package. */
    public function assertWorkbook(string $path): void
    {
        $this->workbook->assertWorkbook($path);
    }

    /** Data rows of the kind's sheet (header and empty rows not counted). */
    public function count(string $path, HrImportKind $kind): int
    {
        $count = 0;

        foreach ($this->rows($path, $kind) as $ignored) {
            $count++;
        }

        return $count;
    }

    /**
     * [Excel row number, values by field (+ `_formula`)] of the kind's sheet.
     *
     * @return Generator<int, array{0: int, 1: array<string, mixed>}>
     */
    public function rows(string $path, HrImportKind $kind): Generator
    {
        $reader = new Reader(new Options(SHOULD_PRESERVE_EMPTY_ROWS: true));

        try {
            $reader->open($path);
        } catch (Throwable) {
            throw self::invalid('not_xlsx');
        }

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                if (ImportText::key($sheet->getName()) !== ImportText::key($kind->sheet())) {
                    continue;
                }

                $columns = null;
                $number = 0;

                foreach ($sheet->getRowIterator() as $row) {
                    $number++;

                    if ($columns === null) {
                        $columns = $this->header($kind, $row);

                        continue;
                    }

                    $values = $this->values($row, $columns);

                    if ($values !== null) {
                        yield [$number, $values];
                    }
                }

                if ($columns === null) {
                    throw self::invalid('missing_header', ['sheet' => $kind->sheet()]);
                }

                return;
            }
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable) {
            throw self::invalid('not_xlsx');
        } finally {
            $reader->close();
        }

        throw self::invalid('no_sheet', ['sheet' => $kind->sheet()]);
    }

    /** @return array<int, string> column index → field */
    private function header(HrImportKind $kind, Row $row): array
    {
        $known = [];

        foreach ($kind->columns() as $header => $field) {
            $known[ImportText::key($header)] = $field;
        }

        $columns = [];

        foreach ($row->cells as $index => $cell) {
            $field = $known[ImportText::key($cell instanceof StringCell ? $cell->getValue() : '')] ?? null;

            if ($field !== null && ! in_array($field, $columns, true)) {
                $columns[$index] = $field;
            }
        }

        foreach ($kind->requiredFields() as $field) {
            if (! in_array($field, $columns, true)) {
                throw self::invalid('missing_column', ['sheet' => $kind->sheet(), 'column' => (string) array_search($field, $kind->columns(), true)]);
            }
        }

        return $columns;
    }

    /**
     * @param  array<int, string>  $columns
     * @return array<string, mixed>|null null for an empty row
     */
    private function values(Row $row, array $columns): ?array
    {
        $values = [];
        $formula = [];

        foreach ($columns as $index => $field) {
            $cell = $row->cells[$index] ?? null;

            if (! $cell instanceof Cell) {
                continue;
            }

            if ($cell instanceof FormulaCell) {
                $value = self::scalar($cell->getComputedValue());

                if ($value === null || $value === '') {
                    $formula[] = $field;

                    continue;
                }
            } elseif ($cell instanceof ErrorCell) {
                $formula[] = $field;

                continue;
            } else {
                $value = self::scalar($cell->getValue());
            }

            if ($value !== null && $value !== '') {
                $values[$field] = $value;
            }
        }

        if ($values === [] && $formula === []) {
            return null;
        }

        if ($formula !== []) {
            $values['_formula'] = $formula;
        }

        return $values;
    }

    private static function scalar(mixed $value): string|int|float|bool|null
    {
        return match (true) {
            $value === null => null,
            $value instanceof DateTimeImmutable => $value->format('Y-m-d'),
            $value instanceof DateInterval => null,
            is_int($value), is_float($value), is_bool($value), is_string($value) => $value,
            default => null,
        };
    }

    /** @param  array<string, string>  $params */
    private static function invalid(string $code, array $params = []): ValidationException
    {
        return ValidationException::withMessages(['file' => __('hr_import.file.'.$code, $params)]);
    }
}
