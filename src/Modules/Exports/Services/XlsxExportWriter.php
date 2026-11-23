<?php

declare(strict_types=1);

namespace Modules\Exports\Services;

use DateTimeImmutable;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\BooleanCell;
use OpenSpout\Common\Entity\Cell\DateTimeCell;
use OpenSpout\Common\Entity\Cell\EmptyCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Properties;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;
use ZipArchive;

/**
 * One sheet: a header row of column labels, then one row per item. Text is always a string cell (formula guard in
 * CellValue), numbers and dates are typed; the file carries no author or user-derived metadata.
 */
final readonly class XlsxExportWriter
{
    /** @param  array<string, string>  $labels  column key → label (viewer's language) */
    public function write(ExportTable $table, array $labels, string $path, string $title): void
    {
        $name = (string) config('app.name');
        $writer = new Writer(new Options(properties: new Properties(
            title: $title, application: $name, creator: $name, lastModifiedBy: $name,
        )));
        $writer->openToFile($path);
        $dateStyle = new Style(format: 'yyyy-mm-dd');
        $dateTimeStyle = new Style(format: 'yyyy-mm-dd hh:mm');
        $columns = array_keys($labels);

        if ($columns !== []) {
            $header = new Style(fontBold: true);
            $writer->addRow(new Row(array_map(
                fn (string $label): Cell => new StringCell(CellValue::guard($label), $header),
                array_values($labels),
            )));
        }

        foreach ($table->rows() as $row) {
            $cells = [];

            foreach ($columns as $column) {
                $value = CellValue::of($row[$column] ?? null);
                $cells[] = match (true) {
                    $value->value instanceof DateTimeImmutable => new DateTimeCell($value->value, $value->kind === 'date' ? $dateStyle : $dateTimeStyle),
                    is_bool($value->value) => new BooleanCell($value->value),
                    is_int($value->value), is_float($value->value) => new NumericCell($value->value),
                    is_string($value->value) => new StringCell($value->value),
                    default => new EmptyCell(null),
                };
            }

            $writer->addRow(new Row($cells));
        }

        $writer->close();
        $this->keepCarriageReturns($path);
    }

    /**
     * Several named sheets (the store workbook, D8): a bold header row, then typed rows. Every string is text (formula
     * guard), numbers are numeric, dates are date cells; null is an empty cell.
     *
     * @param  array<string, array{headers: list<string>, rows: list<list<string|int|float|DateTimeImmutable|null>>}>  $sheets
     */
    public function writeSheets(array $sheets, string $path, string $title): void
    {
        $name = (string) config('app.name');
        $writer = new Writer(new Options(properties: new Properties(
            title: $title, application: $name, creator: $name, lastModifiedBy: $name,
        )));
        $writer->openToFile($path);
        $dateStyle = new Style(format: 'yyyy-mm-dd');
        $header = new Style(fontBold: true);
        $first = true;

        foreach ($sheets as $sheetName => $sheet) {
            if (! $first) {
                $writer->addNewSheetAndMakeItCurrent();
            }

            $first = false;
            $writer->getCurrentSheet()->setName($sheetName);
            $writer->addRow(new Row(array_map(
                fn (string $label): Cell => new StringCell(CellValue::guard($label), $header),
                $sheet['headers'],
            )));

            foreach ($sheet['rows'] as $row) {
                $writer->addRow(new Row(array_map(fn (string|int|float|DateTimeImmutable|null $value): Cell => match (true) {
                    $value instanceof DateTimeImmutable => new DateTimeCell($value, $dateStyle),
                    is_int($value), is_float($value) => new NumericCell($value),
                    is_string($value) && $value !== '' => new StringCell(CellValue::guard($value)),
                    default => new EmptyCell(null),
                }, $row)));
            }
        }

        $writer->close();
        $this->keepCarriageReturns($path);
    }

    /**
     * Form-like sheets (the room inventory, ROOMS_PLAN §5): free rows, no header row of their own; the first row (the
     * form's title) is bold. Every string is text (formula guard), numbers numeric, null an empty cell. Right-to-left.
     *
     * @param  array<string, list<array<int, string|int|float|null>>>  $sheets  sheet name → rows
     */
    public function writeForms(array $sheets, string $path, string $title): void
    {
        $name = (string) config('app.name');
        $writer = new Writer(new Options(properties: new Properties(
            title: $title, application: $name, creator: $name, lastModifiedBy: $name,
        )));
        $writer->openToFile($path);
        $bold = new Style(fontBold: true);
        $first = true;

        foreach ($sheets as $sheetName => $rows) {
            if (! $first) {
                $writer->addNewSheetAndMakeItCurrent();
            }

            $first = false;
            $sheet = $writer->getCurrentSheet();
            $sheet->setName($sheetName);
            $sheet->setSheetView((new SheetView)->withRightToLeft(true));

            foreach ($rows as $i => $row) {
                $writer->addRow(new Row(array_values(array_map(fn (string|int|float|null $value): Cell => match (true) {
                    is_int($value), is_float($value) => new NumericCell($value),
                    is_string($value) && $value !== '' => new StringCell(CellValue::guard($value), $i === 0 ? $bold : null),
                    default => new EmptyCell(null),
                }, $row))));
            }
        }

        $writer->close();
        $this->keepCarriageReturns($path);
    }

    /**
     * OpenSpout writes a carriage return raw, and every XML reader turns it into a line feed: "\r=1" would come back
     * as "\n=1". A character reference keeps the text exactly as the list showed it.
     */
    private function keepCarriageReturns(string $path): void
    {
        $zip = new ZipArchive;

        if ($zip->open($path) !== true) {
            throw new RuntimeException('Cannot reopen the export file.');
        }

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            $xml = is_string($name) && str_starts_with($name, 'xl/worksheets/') ? $zip->getFromIndex($i) : false;

            if (is_string($name) && is_string($xml) && str_contains($xml, "\r")) {
                $zip->addFromString($name, str_replace("\r", '&#13;', $xml));
            }
        }

        $zip->close();
    }
}
