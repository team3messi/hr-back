<?php

declare(strict_types=1);

namespace Modules\Store\Services\Import;

use DateInterval;
use DateTimeImmutable;
use Generator;
use Illuminate\Validation\ValidationException;
use Modules\Store\Enums\StoreImportSheet;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\BooleanCell;
use OpenSpout\Common\Entity\Cell\DateIntervalCell;
use OpenSpout\Common\Entity\Cell\DateTimeCell;
use OpenSpout\Common\Entity\Cell\ErrorCell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Options;
use OpenSpout\Reader\XLSX\Reader;
use Throwable;
use ZipArchive;

/**
 * Reads the store workbook (§1, §4 "File"): an .xlsx checked by CONTENT (an OOXML spreadsheet package, no macros, a
 * bounded unpacked size), the two sheets by NAME, the columns by HEADER (trimmed, diacritics ignored), cell VALUES
 * only: a formula imports its cached value; a formula without one (or an error cell) is listed in `_formula` and the
 * row becomes an error. Nothing in the file is ever evaluated.
 */
final class WorkbookParser
{
    /** Header → field, per sheet. The ignored columns (ت, المسلّمة, المتبقي, التوقيع) are absent. */
    public const array COLUMNS = [
        'items' => [
            'اسم المادة' => 'name',
            'الكمية الداخلة للمخزن' => 'quantity',
            'ملاحظات' => 'notes',
            'تاريخ الإدخال' => 'opened_on',
            'الفئة' => 'category',
            'الوحدة' => 'unit',
            'النوع' => 'kind',
            'تتبع الأرقام التسلسلية' => 'track_serials',
            'الحد الأدنى' => 'min_stock',
        ],
        'handovers' => [
            'اسم المادة' => 'name',
            'الكمية المسلمة' => 'quantity',
            'اسم المستلم' => 'recipient',
            'القسم' => 'department',
            'تاريخ التسليم' => 'date',
            'ملاحظات' => 'notes',
            'الرقم الوظيفي' => 'employee_number',
            'رقم التسليم' => 'handover_number',
        ],
    ];

    /** The columns a sheet cannot do without. */
    private const array REQUIRED = [
        'items' => ['name'],
        'handovers' => ['name', 'quantity', 'date'],
    ];

    /** An unpacked workbook above this is refused (zip bomb guard). */
    private const int MAX_UNPACKED_BYTES = 200 * 1024 * 1024;

    /** Throws 422 on `file` unless the file is an OOXML spreadsheet package (not a CSV, a plain zip or a macro book). */
    public function assertWorkbook(string $path): void
    {
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw self::invalid('not_xlsx');
        }

        try {
            $unpacked = 0;

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $unpacked += is_array($stat) ? $stat['size'] : 0;
            }

            $types = $zip->getFromName('[Content_Types].xml');
            $isSheet = is_string($types) && str_contains($types, 'spreadsheetml.sheet.main+xml') && $zip->locateName('xl/workbook.xml') !== false;

            if (! $isSheet || $zip->locateName('xl/vbaProject.bin') !== false) {
                throw self::invalid('not_xlsx');
            }

            if ($unpacked > self::MAX_UNPACKED_BYTES) {
                throw self::invalid('too_large_unpacked');
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * Rows per sheet present in the file (header and empty rows not counted); throws 422 when no sheet is found or a
     * required column is missing.
     *
     * @return array<string, int> sheet value → row count
     */
    public function count(string $path): array
    {
        $counts = [];

        foreach ($this->rows($path) as [$sheet]) {
            $counts[$sheet->value] = ($counts[$sheet->value] ?? 0) + 1;
        }

        return $counts;
    }

    /**
     * The data rows: [sheet, Excel row number, values by field (+ `_formula`: fields whose formula had no value)].
     *
     * @return Generator<int, array{0: StoreImportSheet, 1: int, 2: array<string, mixed>}>
     */
    public function rows(string $path): Generator
    {
        $reader = new Reader(new Options(SHOULD_PRESERVE_EMPTY_ROWS: true));

        try {
            $reader->open($path);
        } catch (Throwable) {
            throw self::invalid('not_xlsx');
        }

        try {
            $found = false;

            foreach ($reader->getSheetIterator() as $sheetEntry) {
                $sheet = self::sheet($sheetEntry->getName());

                if ($sheet === null) {
                    continue;
                }

                $found = true;
                $columns = null;
                $number = 0;

                foreach ($sheetEntry->getRowIterator() as $row) {
                    $number++;

                    if ($columns === null) {
                        $columns = $this->header($sheet, $row);

                        continue;
                    }

                    $values = $this->values($row, $columns);

                    if ($values !== null) {
                        yield [$sheet, $number, $values];
                    }
                }

                if ($columns === null) {
                    throw self::invalid('missing_header', ['sheet' => $sheet->title()]);
                }
            }
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable) {
            throw self::invalid('not_xlsx');
        } finally {
            $reader->close();
        }

        if (! $found) {
            throw self::invalid('no_sheets', ['items' => StoreImportSheet::Items->title(), 'handovers' => StoreImportSheet::Handovers->title()]);
        }
    }

    /** @return array<int, string> column index → field */
    private function header(StoreImportSheet $sheet, Row $row): array
    {
        $known = [];

        foreach (self::COLUMNS[$sheet->value] as $header => $field) {
            $known[ImportText::key($header)] = $field;
        }

        $columns = [];

        foreach ($row->cells as $index => $cell) {
            $field = $known[ImportText::key(self::plain($cell))] ?? null;

            if ($field !== null && ! in_array($field, $columns, true)) {
                $columns[$index] = $field;
            }
        }

        foreach (self::REQUIRED[$sheet->value] as $field) {
            if (! in_array($field, $columns, true)) {
                throw self::invalid('missing_column', ['sheet' => $sheet->title(), 'column' => (string) array_search($field, self::COLUMNS[$sheet->value], true)]);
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

            if ($cell === null) {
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

    private static function sheet(string $name): ?StoreImportSheet
    {
        foreach (StoreImportSheet::cases() as $sheet) {
            if (ImportText::key($name) === ImportText::key($sheet->title())) {
                return $sheet;
            }
        }

        return null;
    }

    /** A cell value as JSON-safe scalar: dates as Y-m-d, numbers as int / float, the rest as text. */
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

    private static function plain(Cell $cell): string
    {
        if ($cell instanceof FormulaCell) {
            $value = $cell->getComputedValue();
        } elseif ($cell instanceof NumericCell || $cell instanceof BooleanCell || $cell instanceof DateTimeCell || $cell instanceof DateIntervalCell || $cell instanceof ErrorCell) {
            return '';
        } else {
            $value = $cell->getValue();
        }

        return is_string($value) ? $value : '';
    }

    /** @param  array<string, string>  $params */
    private static function invalid(string $code, array $params = []): ValidationException
    {
        return ValidationException::withMessages(['file' => __('store_import.file.'.$code, $params)]);
    }
}
