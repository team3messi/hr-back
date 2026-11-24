<?php

declare(strict_types=1);

namespace Modules\HrImports\Services;

use Modules\Exports\Services\XlsxExportWriter;
use Modules\HrImports\Enums\HrImportKind;

/** The blank workbook of a kind: one sheet with the kind's name and its header row (the reader's exact layout). */
final readonly class HrImportTemplate
{
    public function __construct(private XlsxExportWriter $writer) {}

    /** Writes it to $path; returns the download name. */
    public function write(HrImportKind $kind, string $path): string
    {
        $this->writer->writeSheets([$kind->sheet() => ['headers' => array_keys($kind->columns()), 'rows' => []]], $path, $kind->sheet());

        return "hr-import-{$kind->value}-template.xlsx";
    }
}
