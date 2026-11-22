<?php

declare(strict_types=1);

namespace Modules\Exports\Services;

use Illuminate\Support\Facades\File;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

/**
 * The same table as the xlsx, as a PDF (RTL in Arabic). Every value is HTML-escaped and no remote resource is loaded
 * (as MpdfLetterRenderer).
 */
final readonly class PdfExportWriter
{
    private const string FONT = 'dejavusans';

    /** @param  array<string, string>  $labels */
    public function write(ExportTable $table, array $labels, string $path, string $title, bool $rtl): void
    {
        $tempDir = storage_path('app/mpdf-tmp');
        File::ensureDirectoryExists($tempDir);

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4-L',
            'tempDir' => $tempDir,
            'default_font' => self::FONT,
            'directionality' => $rtl ? 'rtl' : 'ltr',
            'autoScriptToLang' => false,
            'autoLangToFont' => false,
            'margin_top' => 12,
            'margin_bottom' => 12,
            'margin_left' => 8,
            'margin_right' => 8,
        ]);
        $mpdf->SetTitle($title);
        $mpdf->SetCreator((string) config('app.name'));
        $mpdf->SetAuthor((string) config('app.name'));

        $dir = $rtl ? 'rtl' : 'ltr';
        $html = '<html dir="'.$dir.'"><head><style>'
            .'body { font-family: dejavusans; font-size: 7pt; } h1 { font-size: 12pt; margin-bottom: 3mm; }'
            .'table { border-collapse: collapse; width: 100%; } th { background: #eee; }'
            .'th, td { border: 0.2mm solid #999; padding: 1mm; vertical-align: top; }'
            .'</style></head><body><h1>'.e($title).'</h1><table><thead><tr>';

        foreach ($labels as $label) {
            $html .= '<th>'.e($label).'</th>';
        }

        $html .= '</tr></thead><tbody>';
        $columns = array_keys($labels);

        foreach ($table->rows() as $row) {
            $html .= '<tr>';

            foreach ($columns as $column) {
                $html .= '<td>'.e(CellValue::of($row[$column] ?? null)->display()).'</td>';
            }

            $html .= '</tr>';
        }

        $mpdf->WriteHTML($html.'</tbody></table></body></html>');
        $mpdf->Output($path, Destination::FILE);
    }
}
