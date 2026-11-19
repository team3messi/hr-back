<?php

declare(strict_types=1);

namespace Modules\Letters\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use Modules\Letters\Contracts\LetterRenderer;
use Modules\Letters\Contracts\RenderedLetter;
use Modules\Letters\Enums\LetterKind;
use Modules\Letters\Models\LetterTemplate;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

/**
 * G1 with mPDF: plain-text templates with {{placeholders}}, Arabic right-to-left PDFs in the bundled DejaVu Sans (full Arabic glyph coverage; XB Riyaz lacks the Arabic kaf/yeh forms).
 * Everything that comes from a template or a value is HTML-escaped, so a template or a name can never inject markup.
 */
final class MpdfLetterRenderer implements LetterRenderer
{
    public const string FONT = 'dejavusans';

    /** Filled by pdf(), left in place by render(). */
    private const array PDF_PLACEHOLDERS = ['number', 'date'];

    public function render(LetterKind $kind, array $values): RenderedLetter
    {
        $template = LetterTemplate::query()->where('kind', $kind)->where('is_active', true)->first();

        if (! $template instanceof LetterTemplate) {
            throw ValidationException::withMessages(['template' => __('letters.no_active_template')]);
        }

        $allowed = array_diff($kind->placeholders(), self::PDF_PLACEHOLDERS);
        $body = e($template->body_ar);

        $body = (string) preg_replace_callback('/\{\{\s*([a-z_]+)\s*\}\}/', function (array $match) use ($allowed, $values): string {
            $name = $match[1];

            if (in_array($name, self::PDF_PLACEHOLDERS, true)) {
                return '{{'.$name.'}}';
            }

            if (! in_array($name, $allowed, true)) {
                return '';
            }

            $value = $values[$name] ?? null;

            return $value === null ? '' : e((string) $value);
        }, $body);

        return new RenderedLetter($kind, $template->id, $template->name_ar, nl2br($body, false));
    }

    public function pdf(RenderedLetter $letter, ?string $number = null, ?CarbonInterface $date = null): string
    {
        $draft = $number === null;
        $numberText = e($number ?? '—');
        $dateText = $date === null ? '—' : e($date->toDateString());
        $body = str_replace(['{{number}}', '{{date}}'], [$numberText, $dateText], $letter->bodyHtml);
        $title = e($letter->title);

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4',
            'tempDir' => $this->tempDir(),
            'default_font' => self::FONT,
            'directionality' => 'rtl',
            // No automatic font switching: mPDF would swap Arabic text to XB Riyaz, which lacks Arabic glyphs.
            'autoScriptToLang' => false,
            'autoLangToFont' => false,
            'margin_top' => 25,
            'margin_bottom' => 20,
        ]);
        $mpdf->SetTitle($letter->title);
        $mpdf->SetCreator((string) config('app.name'));

        if ($draft) {
            $mpdf->SetWatermarkText('مسودة / DRAFT', 0.08);
            $mpdf->showWatermarkText = true;
        }

        $mpdf->WriteHTML(<<<HTML
            <html dir="rtl"><head><style>
                body { font-family: dejavusans; font-size: 13pt; line-height: 1.8; }
                h1 { text-align: center; font-size: 18pt; margin-bottom: 4mm; }
                .meta { font-size: 11pt; color: #444; margin-bottom: 8mm; }
            </style></head><body>
                <div class="meta">الرقم: {$numberText}<br>التاريخ: {$dateText}</div>
                <h1>{$title}</h1>
                <div>{$body}</div>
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
