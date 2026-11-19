<?php

declare(strict_types=1);

namespace Modules\Letters\Contracts;

use Modules\Letters\Enums\LetterKind;

/**
 * A letter rendered from a template: the FROZEN text to store with the case at issue (G1: "a letter's text is
 * frozen at issue"). Store title + body_html (+ template_id for traceability) and render the PDF from them later;
 * never re-render from the template, which HR may edit afterwards.
 */
final readonly class RenderedLetter
{
    public function __construct(
        public LetterKind $kind,
        public ?string $templateId,
        public string $title,
        /** Safe HTML: the template's markup with every placeholder value HTML-escaped. */
        public string $bodyHtml,
    ) {}
}
