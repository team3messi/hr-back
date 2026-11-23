<?php

declare(strict_types=1);

namespace Modules\Store\Services\Import;

use DateTimeImmutable;
use Generator;
use Illuminate\Validation\ValidationException;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\ErrorCell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Options;
use OpenSpout\Reader\XLSX\Reader;
use Throwable;

/**
 * Reads the room inventory forms (RM-R10, the room form): ONE SHEET PER ROOM laid out like the paper form. The labels
 * "اسم الغرفة / او القسم", "تاريخ الجرد" and "اسم مسؤول الغرفة" are cells (the value after the colon in the same cell,
 * else the next non-empty cell of the row); the table is found by its column titles (ت · اسم المادة أو الغرض · العدد
 * · الحالة, optional الرقم التسلسلي · ملاحظات). Cell VALUES only, as WorkbookParser.
 *
 * A sheet without any table line yields nothing (the blank template imports as "nothing to import").
 * Per sheet (`sheet` = its 1-based index as a string) it yields ONE room row (data._kind = room: room, date,
 * responsible, _missing = the labels / table not found), at the room label's row (else row 1), then one row per
 * table line.
 */
final class RoomWorkbookParser
{
    public const string ROOM_KIND = 'room';

    /** Label → field (compared without spaces, colons and diacritics). */
    private const array LABELS = [
        'اسم الغرفة / او القسم' => 'room',
        'تاريخ الجرد' => 'date',
        'اسم مسؤول الغرفة' => 'responsible',
    ];

    /** Table column title → field. */
    private const array COLUMNS = [
        'اسم المادة أو الغرض' => 'name',
        'العدد' => 'quantity',
        'الحالة' => 'condition',
        'الرقم التسلسلي' => 'serial',
        'ملاحظات' => 'notes',
    ];

    private const array REQUIRED_COLUMNS = ['name', 'quantity', 'condition'];

    /** A workbook holds at most this many rooms. */
    private const int MAX_SHEETS = 300;

    /** @return array<string, int> sheet index → line count */
    public function count(string $path): array
    {
        $counts = [];

        foreach ($this->rows($path) as [$sheet, , $values]) {
            $counts[$sheet] = ($counts[$sheet] ?? 0) + (($values['_kind'] ?? null) === self::ROOM_KIND ? 0 : 1);
        }

        return $counts;
    }

    /**
     * @return Generator<int, array{0: string, 1: int, 2: array<string, mixed>}> [sheet index, Excel row, values]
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
            $index = 0;

            foreach ($reader->getSheetIterator() as $sheetEntry) {
                if (++$index > self::MAX_SHEETS) {
                    throw self::invalid('too_many_sheets', ['max' => self::MAX_SHEETS]);
                }

                yield from $this->sheet((string) $index, $sheetEntry->getRowIterator());
            }

            if ($index === 0) {
                throw self::invalid('not_xlsx');
            }
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable) {
            throw self::invalid('not_xlsx');
        } finally {
            $reader->close();
        }
    }

    /**
     * @param  iterable<int, Row>  $rows
     * @return Generator<int, array{0: string, 1: int, 2: array<string, mixed>}>
     */
    private function sheet(string $sheet, iterable $rows): Generator
    {
        $meta = ['_kind' => self::ROOM_KIND];
        $metaRow = null;
        $columns = null;
        $table = false;
        $lines = [];
        $number = 0;

        foreach ($rows as $row) {
            $number++;
            $cells = array_values($row->cells);
            $label = $this->label($cells);

            if ($label !== null) {
                [$field, $value] = $label;
                $meta[$field] ??= $value;

                if ($field === 'room') {
                    $metaRow ??= $number;
                }

                if ($field === 'responsible') {
                    $columns = null; // the table ends at the responsible's line
                }

                continue;
            }

            $header = $this->header($cells);

            if ($header !== null) {
                $columns = $header;
                $table = true;

                continue;
            }

            if ($columns !== null) {
                $values = $this->line($cells, $columns);

                if ($values !== null) {
                    $lines[] = [$number, $values];
                }
            }
        }

        if ($lines === []) {
            return; // nothing to import (e.g. the blank template's sheet): no room row, no choice, no error
        }

        $missing = [];

        foreach (self::LABELS as $field) {
            if (! array_key_exists($field, $meta) && $field !== 'date') {
                $missing[] = $field;
            }
        }

        if (! $table) {
            $missing[] = 'table';
        }

        if ($missing !== []) {
            $meta['_missing'] = $missing;
        }

        // The room row sits on the room label's row; without one, on a row number no line uses.
        $metaRow ??= $this->freeRow(array_column($lines, 0));

        yield [$sheet, $metaRow, $meta];

        foreach ($lines as [$lineRow, $values]) {
            yield [$sheet, $lineRow, $values];
        }
    }

    /** @param  list<int>  $used */
    private function freeRow(array $used): int
    {
        $row = 1;

        while (in_array($row, $used, true)) {
            $row++;
        }

        return $row;
    }

    /**
     * A label cell and its value.
     *
     * @param  list<Cell>  $cells
     * @return array{0: string, 1: string|int|float|bool|null}|null
     */
    private function label(array $cells): ?array
    {
        foreach ($cells as $i => $cell) {
            $text = self::text($cell);

            if ($text === '') {
                continue;
            }

            $head = str_contains($text, ':') ? mb_substr($text, 0, (int) mb_strpos($text, ':')) : $text;
            $after = str_contains($text, ':') ? trim(mb_substr($text, (int) mb_strpos($text, ':') + 1)) : '';

            foreach (self::LABELS as $label => $field) {
                if (self::labelKey($head) !== self::labelKey($label)) {
                    continue;
                }

                if ($after !== '') {
                    return [$field, $after];
                }

                foreach (array_slice($cells, $i + 1) as $next) {
                    $value = self::value($next);

                    if ($value !== null && $value !== '') {
                        return [$field, $value];
                    }
                }

                return [$field, null];
            }

            return null; // only the first non-empty cell of a row can be a label
        }

        return null;
    }

    /**
     * The table's header row: column index → field.
     *
     * @param  list<Cell>  $cells
     * @return array<int, string>|null
     */
    private function header(array $cells): ?array
    {
        $known = [];

        foreach (self::COLUMNS as $title => $field) {
            $known[self::labelKey($title)] = $field;
        }

        $columns = [];

        foreach ($cells as $i => $cell) {
            $field = $known[self::labelKey(self::text($cell))] ?? null;

            if ($field !== null && ! in_array($field, $columns, true)) {
                $columns[$i] = $field;
            }
        }

        foreach (self::REQUIRED_COLUMNS as $field) {
            if (! in_array($field, $columns, true)) {
                return null;
            }
        }

        return $columns;
    }

    /**
     * @param  list<Cell>  $cells
     * @param  array<int, string>  $columns
     * @return array<string, mixed>|null null for an empty line
     */
    private function line(array $cells, array $columns): ?array
    {
        $values = [];
        $formula = [];

        foreach ($columns as $i => $field) {
            $cell = $cells[$i] ?? null;

            if ($cell === null) {
                continue;
            }

            if (($cell instanceof FormulaCell && in_array(self::value($cell), [null, ''], true)) || $cell instanceof ErrorCell) {
                $formula[] = $field;

                continue;
            }

            $value = self::value($cell);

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

    /** A label / title compared without spaces, colons, diacritics or hamza forms. */
    private static function labelKey(string $text): string
    {
        return (string) preg_replace('/[\s:：]+/u', '', ImportText::folded($text));
    }

    private static function text(Cell $cell): string
    {
        $value = self::value($cell);

        return is_string($value) ? $value : '';
    }

    private static function value(Cell $cell): string|int|float|bool|null
    {
        $value = $cell instanceof FormulaCell ? $cell->getComputedValue() : $cell->getValue();

        return match (true) {
            $value instanceof DateTimeImmutable => $value->format('Y-m-d'),
            is_int($value), is_float($value), is_bool($value), is_string($value) => $value,
            default => null,
        };
    }

    /** @param  array<string, string|int>  $params */
    private static function invalid(string $code, array $params = []): ValidationException
    {
        return ValidationException::withMessages(['file' => __('store_import.file.'.$code, $params)]);
    }
}
