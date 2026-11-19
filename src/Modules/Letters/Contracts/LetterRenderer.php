<?php

declare(strict_types=1);

namespace Modules\Letters\Contracts;

use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;
use Modules\Letters\Enums\LetterKind;

/**
 * Letters (G1, mPDF): fills the ACTIVE template of a kind and turns frozen letters into Arabic RTL PDFs.
 * Implemented by Modules\Letters\Services\MpdfLetterRenderer (bound in the Letters provider). Used by thank-you letters,
 * warnings (worker 4) and contract renewal letters (worker 3).
 *
 * Usage (e.g. a renewal letter):
 *   $letter = $renderer->render(LetterKind::ContractRenewal, ['employee_name' => …, 'contract_end_date' => '2027-01-31', …]);
 *   // store $letter->title / $letter->bodyHtml / $letter->templateId on your case (frozen)
 *   $pdf = $renderer->pdf($letter, 'CR-2026-0003', $issuedAt); // binary string; serve it via a signed link
 */
interface LetterRenderer
{
    /**
     * Fills the active template of $kind. Values are plain text (HTML-escaped by the renderer; newlines become <br>).
     * Placeholders without a value render as an empty string; values for placeholders the kind doesn't know are ignored.
     * EXCEPTION: {{number}} and {{date}} are left in place (the number exists only at issue): pdf() fills them.
     *
     * @param  array<string, string|int|float|null>  $values  placeholder name (see LetterKind::placeholders()) => value
     *
     * @throws ValidationException when no template of $kind is active (key `template`)
     */
    public function render(LetterKind $kind, array $values): RenderedLetter;

    /**
     * The PDF (binary string) of a frozen letter: A4, right-to-left, Arabic shaping (DejaVu Sans), the number and
     * date in the header. $number / $date fill {{number}} / {{date}} in the body. Pass $number = null
     * for a not-yet-issued draft: the placeholders show "—" and the page is watermarked "مسودة / DRAFT".
     */
    public function pdf(RenderedLetter $letter, ?string $number = null, ?CarbonInterface $date = null): string;
}
