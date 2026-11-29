<?php

declare(strict_types=1);

namespace Modules\Custody\Services\CountSheet;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Validation\ValidationException;
use Modules\Store\Services\Import\ImportText;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Smalot\PdfParser\Parser as PdfParser;
use Throwable;
use ZipArchive;

/**
 * V49: reads a free-form inventory sheet (Excel, Word or PDF) into rows of {item, quantity, condition, note}.
 *
 * The format is detected by CONTENT, never by the file name: `%PDF-`, or an OOXML package holding
 * `word/document.xml` (Word) or `xl/workbook.xml` (Excel), without macros. Columns are found by their HEADER words
 * (Arabic or English, diacritics ignored): the item column and the quantity column are required, condition and notes
 * are optional, every other column (ت, الفرق, التوقيع ...) is ignored. Only text and cached values are read; nothing in
 * the file is ever executed or evaluated. A PDF must carry real text (a scanned picture has none) and is the least
 * exact of the three: its rows are rebuilt from the text lines.
 */
final class CountSheetReader
{
    public const int MAX_ROWS = 2000;

    /** An unpacked Word / Excel package above this is refused (zip bomb guard). */
    private const int MAX_UNPACKED_BYTES = 100 * 1024 * 1024;

    /** Header words (folded, see ImportText::folded) → field. The first matching column wins. */
    private const array HEADERS = [
        'item' => ['اسم الماده او الغرض', 'اسم الماده', 'الماده', 'الغرض', 'الصنف', 'البيان', 'item', 'item name', 'name', 'description', 'material'],
        'quantity' => ['العدد الفعلي', 'الكميه الفعليه', 'العدد', 'الكميه', 'quantity', 'qty', 'count', 'counted'],
        'condition' => ['الحاله', 'condition', 'status'],
        'note' => ['ملاحظات', 'ملاحظه', 'notes', 'note', 'remarks'],
    ];

    /** @return 'xlsx'|'docx'|'pdf' */
    public function detect(string $path): string
    {
        $head = (string) @file_get_contents($path, false, null, 0, 5);

        if ($head === '%PDF-') {
            return 'pdf';
        }

        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) === true) {
            $names = [];
            $size = 0;

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $names[] = (string) $zip->getNameIndex($i);
                $size += (int) ($zip->statIndex($i)['size'] ?? 0);
            }

            $zip->close();

            $macros = array_filter($names, fn (string $n): bool => str_contains(strtolower($n), 'vbaproject'));

            if ($size <= self::MAX_UNPACKED_BYTES && $macros === []) {
                if (in_array('word/document.xml', $names, true)) {
                    return 'docx';
                }

                if (in_array('xl/workbook.xml', $names, true)) {
                    return 'xlsx';
                }
            }
        }

        throw ValidationException::withMessages(['file' => __('custody.count_file.unsupported')]);
    }

    /**
     * @param  'xlsx'|'docx'|'pdf'  $format
     * @return list<array{row: int, item: string, quantity: string, condition: string, note: string}>
     */
    public function read(string $path, string $format): array
    {
        try {
            $tables = match ($format) {
                'xlsx' => $this->xlsxTables($path),
                'docx' => $this->docxTables($path),
                'pdf' => $this->pdfTables($path),
            };
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable) {
            throw ValidationException::withMessages(['file' => __('custody.count_file.unreadable')]);
        }

        $rows = [];

        foreach ($tables as $table) {
            array_push($rows, ...$this->rowsOf($table, count($rows)));
        }

        if ($rows === []) {
            throw ValidationException::withMessages(['file' => __('custody.count_file.no_rows')]);
        }

        if (count($rows) > self::MAX_ROWS) {
            throw ValidationException::withMessages(['file' => __('custody.count_file.too_many_rows', ['max' => self::MAX_ROWS])]);
        }

        return $rows;
    }

    /**
     * One table = a list of rows of cell texts. The header row is the first row naming an item and a quantity column.
     *
     * @param  list<list<string>>  $table
     * @return list<array{row: int, item: string, quantity: string, condition: string, note: string}>
     */
    private function rowsOf(array $table, int $offset): array
    {
        $columns = null;
        $rows = [];

        foreach ($table as $cells) {
            if ($columns === null) {
                $columns = $this->columns($cells);

                continue;
            }

            $item = ImportText::clean($cells[$columns['item']] ?? '');
            $quantity = ImportText::clean($cells[$columns['quantity']] ?? '');

            if ($item === '' && $quantity === '') {
                continue;
            }

            $rows[] = [
                'row' => $offset + count($rows) + 1,
                'item' => $item,
                'quantity' => $quantity,
                'condition' => isset($columns['condition']) ? ImportText::clean($cells[$columns['condition']] ?? '') : '',
                'note' => isset($columns['note']) ? ImportText::clean($cells[$columns['note']] ?? '') : '',
            ];
        }

        return $rows;
    }

    /**
     * @param  list<string>  $cells
     * @return array{item: int, quantity: int, condition?: int, note?: int}|null
     */
    private function columns(array $cells): ?array
    {
        $found = [];

        foreach ($cells as $index => $cell) {
            $text = ImportText::folded($cell);

            foreach (self::HEADERS as $field => $words) {
                if (! isset($found[$field]) && in_array($text, array_map(ImportText::folded(...), $words), true)) {
                    $found[$field] = $index;

                    break;
                }
            }
        }

        return isset($found['item'], $found['quantity']) ? $found : null;
    }

    /** @return list<list<list<string>>> */
    private function xlsxTables(string $path): array
    {
        $reader = new XlsxReader;
        $reader->open($path);
        $tables = [];

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                $table = [];

                foreach ($sheet->getRowIterator() as $row) {
                    $table[] = array_values(array_map(fn (Cell $cell): string => ImportText::clean($cell instanceof FormulaCell ? $cell->getComputedValue() : $cell->getValue()), $row->cells));
                }

                $tables[] = $table;
            }
        } finally {
            $reader->close();
        }

        return $tables;
    }

    /** @return list<list<list<string>>> every Word table as rows of cells */
    private function docxTables(string $path): array
    {
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw ValidationException::withMessages(['file' => __('custody.count_file.unreadable')]);
        }

        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        $dom = new DOMDocument;

        // LIBXML_NONET: no network; entities are never substituted (no LIBXML_NOENT), so an external entity stays text.
        if ($xml === false || ! $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR)) {
            throw ValidationException::withMessages(['file' => __('custody.count_file.unreadable')]);
        }

        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
        $tables = [];

        foreach ($xpath->query('//w:tbl') ?: [] as $tbl) {
            if (! $tbl instanceof DOMElement) {
                continue;
            }

            $table = [];

            foreach ($xpath->query('w:tr', $tbl) ?: [] as $tr) {
                if (! $tr instanceof DOMElement) {
                    continue;
                }

                $cells = [];

                foreach ($xpath->query('w:tc', $tr) ?: [] as $tc) {
                    $cells[] = $tc instanceof DOMElement ? ImportText::clean($this->cellText($xpath, $tc)) : '';
                }

                $table[] = $cells;
            }

            $tables[] = $table;
        }

        return $tables;
    }

    private function cellText(DOMXPath $xpath, DOMElement $cell): string
    {
        $parts = [];

        foreach ($xpath->query('.//w:t', $cell) ?: [] as $t) {
            if ($t instanceof DOMElement) {
                $parts[] = $t->textContent;
            }
        }

        return implode('', $parts);
    }

    /**
     * A PDF has no tables, only positioned text: each text line is split into cells at tabs / runs of spaces and read
     * like a table row.
     *
     * @return list<list<list<string>>>
     */
    private function pdfTables(string $path): array
    {
        $text = (new PdfParser)->parseFile($path)->getText();

        if (trim($text) === '') {
            throw ValidationException::withMessages(['file' => __('custody.count_file.pdf_no_text')]);
        }

        $table = [];

        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $cells = array_values(array_filter(array_map(trim(...), preg_split('/\t+|\s{2,}/u', $line) ?: []), fn (string $c): bool => $c !== ''));

            if (count($cells) >= 2) {
                $table[] = $cells;
            }
        }

        return [$table];
    }
}
