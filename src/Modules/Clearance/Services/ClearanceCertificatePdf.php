<?php

declare(strict_types=1);

namespace Modules\Clearance\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\File;
use Modules\Employees\Models\Employee;
use Modules\Shared\Services\PrintLayout;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

/**
 * The clearance certificate PDF (mPDF, Arabic right to left, the letters' DejaVu Sans). Every value is HTML-escaped
 * (like letters), so a name can never inject markup. It names the employee only: no item, custody or case detail.
 */
final class ClearanceCertificatePdf
{
    public const string FONT = 'dejavusans';

    public function __construct(private readonly PrintLayout $layout) {}

    public function render(Employee $employee, CarbonInterface $terminatedAt, CarbonInterface $issuedAt, ?CarbonInterface $supersedes): string
    {
        $name = e($employee->full_name_ar);
        $number = e((string) $employee->employee_number);
        $terminated = e($terminatedAt->toDateString());
        $issued = e($issuedAt->toDateString());
        $title = e(__('clearance.certificate.title', [], 'ar'));
        $body = e(__('clearance.certificate.body', ['name' => '{{name}}', 'number' => '{{number}}', 'date' => '{{date}}'], 'ar'));
        $body = str_replace(['{{name}}', '{{number}}', '{{date}}'], [$name, $number, $terminated], $body);
        $issuedLabel = e(__('clearance.certificate.issued_on', [], 'ar'));
        $supersedesLine = $supersedes === null ? '' : '<p class="meta">'.e(__('clearance.certificate.supersedes', ['date' => $supersedes->toDateString()], 'ar')).'</p>';

        $fontSize = $this->layout->fontSize();
        $fontFamily = $this->layout->fontFamily();
        $signature = $this->layout->signatureHtml();

        $mpdf = new Mpdf($this->layout->mpdfConfig($this->tempDir()));
        $this->layout->apply($mpdf);
        $mpdf->SetTitle(__('clearance.certificate.title', [], 'ar'));
        $mpdf->SetCreator((string) config('app.name'));
        $mpdf->WriteHTML(<<<HTML
            <html dir="rtl"><head><style>
                body { font-family: {$fontFamily}; font-size: {$fontSize}pt; line-height: 1.8; }
                h1 { text-align: center; font-size: 18pt; margin-bottom: 6mm; }
                .meta { font-size: 11pt; color: #444; }
            </style></head><body>
                <div class="meta">{$issuedLabel}: {$issued}</div>
                <h1>{$title}</h1>
                <p>{$body}</p>
                {$supersedesLine}
                {$signature}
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
