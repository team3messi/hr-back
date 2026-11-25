<?php

declare(strict_types=1);

namespace Modules\Custody\Services;

use Illuminate\Support\Facades\File;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

/**
 * The room count form as a PDF (the room inventory form layout): A4, 1.27 cm margins, Arabic right to left, the form's order and column
 * widths; title 16 pt, text 12 pt, table 11 pt. mPDF ships no Arial, so the letters' DejaVu Sans is used. Every value
 * is HTML-escaped, so a name or an item can never inject markup.
 */
final class RoomCountPdf
{
    private const string FONT = 'dejavusans';

    private const float MARGIN_MM = 12.7;

    public function render(RoomCountForm $form): string
    {
        $total = array_sum(RoomCountForm::COLUMN_TWIPS);
        $widths = array_map(fn (int $w): string => round($w / $total * 100, 2).'%', RoomCountForm::COLUMN_TWIPS);
        $head = '';

        foreach (RoomCountForm::HEADERS as $i => $label) {
            $head .= '<th style="width: '.$widths[$i].'">'.e($label).'</th>';
        }

        $rows = '';

        foreach ($form->rows as $i => $row) {
            $rows .= '<tr><td class="c">'.($i + 1).'</td><td>'.e($row['item']).'</td><td class="c">'.e($row['quantity']).'</td><td class="c">'.e($row['condition']).'</td><td class="c">'.e($row['difference']).'</td></tr>';
        }

        if ($rows === '') {
            $rows = '<tr><td class="c">&nbsp;</td><td></td><td></td><td></td><td></td></tr>';
        }

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4',
            'tempDir' => $this->tempDir(),
            'default_font' => self::FONT,
            'directionality' => 'rtl',
            'autoScriptToLang' => false,
            'autoLangToFont' => false,
            'margin_top' => self::MARGIN_MM,
            'margin_bottom' => self::MARGIN_MM,
            'margin_left' => self::MARGIN_MM,
            'margin_right' => self::MARGIN_MM,
        ]);
        $mpdf->SetTitle(RoomCountForm::TITLE);
        $mpdf->SetCreator((string) config('app.name'));
        $title = e(RoomCountForm::TITLE);
        $roomLabel = e(RoomCountForm::ROOM_LABEL);
        $dateLabel = e(RoomCountForm::DATE_LABEL);
        $responsibleLabel = e(RoomCountForm::RESPONSIBLE_LABEL);
        $signatureLabel = e(RoomCountForm::SIGNATURE_LABEL);
        $signedDateLabel = e(RoomCountForm::SIGNED_DATE_LABEL);
        $room = e($form->room);
        $date = e($form->countDate);
        $responsible = e($form->responsible);
        $signature = e($form->signature);
        $signedDate = e($form->signedDate);
        $differences = $form->differences === '' ? '' : '<p>'.e($form->differences).'</p>';
        $mpdf->WriteHTML(<<<HTML
            <html dir="rtl"><head><style>
                body { font-family: dejavusans; font-size: 12pt; }
                h1 { font-size: 16pt; font-weight: bold; margin: 0 0 4mm 0; }
                p { margin: 0 0 3mm 0; }
                table { width: 100%; border-collapse: collapse; margin: 2mm 0 5mm 0; font-size: 11pt; }
                th, td { border: 0.5pt solid #000; padding: 1.4mm; vertical-align: middle; text-align: right; }
                th { font-weight: bold; }
                th, .c { text-align: center; }
                .sign p { margin: 0 0 2mm 0; }
            </style></head><body>
                <h1>{$title}</h1>
                <p>{$roomLabel} {$room}</p>
                <p>{$dateLabel} {$date}</p>
                <table><thead><tr>{$head}</tr></thead><tbody>{$rows}</tbody></table>
                {$differences}
                <div class="sign">
                    <p>{$responsibleLabel} {$responsible}</p>
                    <p>{$signatureLabel} {$signature}</p>
                    <p>{$signedDateLabel} {$signedDate}</p>
                </div>
            </body></html>
            HTML);

        return $mpdf->Output('', Destination::STRING_RETURN);
    }

    private function tempDir(): string
    {
        $dir = storage_path('app/mpdf-tmp');
        File::ensureDirectoryExists($dir);

        return $dir;
    }
}
