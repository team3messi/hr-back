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
