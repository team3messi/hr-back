<?php

declare(strict_types=1);

namespace Modules\Shared\Services;

use Mpdf\Config\ConfigVariables;
use Mpdf\Config\FontVariables;
use Mpdf\Mpdf;

/**
 * The one layout of every printed document (clearance certificate, letters, warnings), from the system settings:
 * the logo and organization name at the top, a footer line with page numbers, the body font size and the signature
 * block. Every value is HTML-escaped (a setting can never inject markup); the logo is a validated PNG / JPEG data URI.
 */
final readonly class PrintLayout
{
    /** The fonts a printed document may use (all cover Arabic; Tajawal is bundled in resources/fonts, the rest ship with mPDF). */
    public const array FONTS = ['tajawal', 'dejavusans', 'dejavuserif', 'freeserif', 'freesans'];

    public function __construct(private Settings $settings) {}

    /** Body font size in points. */
    public function fontSize(): int
    {
        return max(10, min(16, (int) $this->settings->get('print_font_size')));
    }

    /** The body font: one of the Arabic fonts bundled with mPDF (anything else falls back to DejaVu Sans). */
    public function fontFamily(): string
    {
        $font = $this->settings->get('print_font_family');

        return is_string($font) && in_array($font, self::FONTS, true) ? $font : 'tajawal';
    }

    /**
     * The mPDF options every printed document shares: A4, right to left, the chosen font (Tajawal is registered from
     * resources/fonts with Arabic shaping on), margins for the header. Pass the document's own extra options.
     *
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    public function mpdfConfig(string $tempDir, array $extra = []): array
    {
        $dirs = (new ConfigVariables)->getDefaults()['fontDir'];
        $fonts = (new FontVariables)->getDefaults()['fontdata'];

        return [
            'mode' => 'utf-8',
            'format' => 'A4',
            'tempDir' => $tempDir,
            'fontDir' => [...$dirs, resource_path('fonts')],
            'fontdata' => $fonts + [
                'tajawal' => ['R' => 'Tajawal-Regular.ttf', 'B' => 'Tajawal-Bold.ttf', 'useOTL' => 0xFF, 'useKashida' => 75],
            ],
            'default_font' => $this->fontFamily(),
            'directionality' => 'rtl',
            // No automatic font switching: mPDF would swap Arabic text to a font without Arabic glyphs.
            'autoScriptToLang' => false,
            'autoLangToFont' => false,
            'margin_top' => $this->marginTop(),
            'margin_bottom' => 20,
            'margin_header' => 6,
            ...$extra,
        ];
    }

    /** The mPDF top margin in mm: room for the header when there is one. */
    public function marginTop(): int
    {
        return $this->hasHeader() ? 25 + ($this->logo() !== null ? 22 : 0) + 14 : 25;
    }

    /** Draws the header and footer on every page; call right after creating the Mpdf. */
    public function apply(Mpdf $mpdf): void
    {
        if ($this->hasHeader()) {
            $mpdf->SetHTMLHeader($this->headerHtml());
        }

        $footer = $this->footerHtml();

        if ($footer !== '') {
            $mpdf->SetHTMLFooter($footer);
        }
    }

    /**
     * The signature block, pinned to the bottom of the page (above the footer): the title over the name, with room to
     * sign. '' when none is set. Written after the body, it lands on the last page.
     */
    public function signatureHtml(): string
    {
        $title = $this->text('print_signer_title');
        $name = $this->text('print_signer_name');

        if ($title === '' && $name === '') {
            return '';
        }

        return '<div style="position: absolute; bottom: 28mm; left: 15mm; width: 70mm; text-align: center;">'
            .($title !== '' ? '<div style="font-weight: bold;">'.$title.'</div>' : '')
            .'<div style="height: 16mm;"></div>'
            .($name !== '' ? '<div>'.$name.'</div>' : '')
            .'</div>';
    }

    public function hasHeader(): bool
    {
        return $this->logo() !== null || $this->text('print_organization_name') !== '' || $this->text('print_header_text') !== '';
    }

    private function headerHtml(): string
    {
        $logo = $this->logo();
        $name = $this->text('print_organization_name');
        $line = $this->text('print_header_text');

        return '<div style="text-align: center; border-bottom: 0.4mm solid #888; padding-bottom: 2mm;">'
            .($logo !== null ? '<img src="'.$logo.'" style="height: 18mm;" /><br />' : '')
            .($name !== '' ? '<div style="font-size: 15pt; font-weight: bold;">'.$name.'</div>' : '')
            .($line !== '' ? '<div style="font-size: 10pt; color: #444;">'.$line.'</div>' : '')
            .'</div>';
    }

    private function footerHtml(): string
    {
        $text = $this->text('print_footer_text');
        $pages = (bool) $this->settings->get('print_show_page_numbers');

        if ($text === '' && ! $pages) {
            return '';
        }

        return '<table width="100%" style="border-top: 0.3mm solid #aaa; font-size: 9pt; color: #555;"><tr>'
            .'<td align="right">'.$text.'</td>'
            .($pages ? '<td align="left" width="20%">{PAGENO} / {nbpg}</td>' : '')
            .'</tr></table>';
    }

    private function text(string $key): string
    {
        $value = $this->settings->get($key);

        return is_string($value) ? e($value) : '';
    }

    /** The logo data URI, re-checked here so a bad stored value is never written into the document. */
    private function logo(): ?string
    {
        $value = $this->settings->get('print_logo');

        return is_string($value) && preg_match('#^data:image/(png|jpeg);base64,[A-Za-z0-9+/=]+$#', $value) === 1 ? $value : null;
    }
}
