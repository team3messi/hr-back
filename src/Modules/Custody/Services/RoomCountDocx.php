<?php

declare(strict_types=1);

namespace Modules\Custody\Services;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use RuntimeException;
use ZipArchive;

/**
 * The room count form as Word (.docx) (the room inventory form layout): the company's own template filled in (PHP zip + DOM, no
 * package), so the layout, fonts and column widths stay the form's. The page becomes A4 (the template is US Letter);
 * the 1.27 cm margins are the template's. Values are set as text nodes (never parsed as XML).
 */
final class RoomCountDocx
{
    private const string W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    /** A4 in twips. */
    private const int A4_WIDTH = 11906;

    private const int A4_HEIGHT = 16838;

    public function render(RoomCountForm $form): string
    {
        $template = resource_path('templates/room-inventory-form.docx');
        $path = (string) tempnam(sys_get_temp_dir(), 'room-form-');

        try {
            if (! copy($template, $path)) {
                throw new RuntimeException('Cannot copy the room form template.');
            }

            $zip = new ZipArchive;

            if ($zip->open($path) !== true) {
                throw new RuntimeException('Cannot open the room form template.');
            }

            $xml = $zip->getFromName('word/document.xml');

            if (! is_string($xml)) {
                throw new RuntimeException('The room form template has no document.');
            }

            $zip->addFromString('word/document.xml', $this->fill($xml, $form));
            $zip->close();
            $content = file_get_contents($path);

            if (! is_string($content)) {
                throw new RuntimeException('Cannot read the room form.');
            }

            return $content;
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    private function fill(string $xml, RoomCountForm $form): string
    {
        $dom = new DOMDocument;
        $dom->preserveWhiteSpace = true;

        if (! $dom->loadXML($xml, LIBXML_NONET)) {
            throw new RuntimeException('The room form template is not valid XML.');
        }

        $xp = new DOMXPath($dom);
        $xp->registerNamespace('w', self::W);
        $body = $this->first($xp, '/w:document/w:body');

        $this->append($xp, $this->paragraphWith($xp, $body, 'اسم الغرفة'), $form->room);
        $this->append($xp, $this->paragraphWith($xp, $body, 'تاريخ الجرد'), $form->countDate);
        $this->addDifferenceColumn($xp);
        $this->rows($xp, $form);
        $responsible = $this->paragraphWith($xp, $body, 'اسم مسؤول الغرفة');
        $this->differencesSummary($xp, $responsible, $form->differences);
        $this->append($xp, $responsible, $form->responsible);
        $this->append($xp, $this->paragraphWith($xp, $body, 'التوقيع'), $form->signature);
        $this->append($xp, $this->paragraphWith($xp, $body, 'التاريخ :'), $form->signedDate);

        $size = $this->first($xp, '/w:document/w:body/w:sectPr/w:pgSz');
        $size->setAttributeNS(self::W, 'w:w', (string) self::A4_WIDTH);
        $size->setAttributeNS(self::W, 'w:h', (string) self::A4_HEIGHT);

        return (string) $dom->saveXML();
    }

    /** The table's data row is the template for every line (numbered ت · item · count · condition). */
    private function rows(DOMXPath $xp, RoomCountForm $form): void
    {
        $template = $this->first($xp, '/w:document/w:body/w:tbl/w:tr[2]');
        $table = $template->parentNode;

        if (! $table instanceof DOMNode) {
            throw new RuntimeException('The room form table has no parent.');
        }

        if ($form->rows === []) {
            return; // an empty form keeps the template's one blank row
        }

        foreach ($form->rows as $i => $row) {
            $tr = $template->cloneNode(true);

            if (! $tr instanceof DOMElement) {
                continue;
            }

            $cells = $xp->query('./w:tc', $tr);

            foreach ([(string) ($i + 1), $row['item'], $row['quantity'], $row['condition'], $row['difference']] as $c => $value) {
                $cell = $cells === false ? null : $cells->item($c);

                if ($cell instanceof DOMElement) {
                    $this->setText($xp, $cell, $value);
                }
            }

            $table->insertBefore($tr, $template);
        }

        $table->removeChild($template);
    }

    /**
     * V38: a fifth column "الفرق" after the condition column: a grid column, and a copy of the condition cell in the
     * header and the data row (the data row is the template of every line). Its width comes out of the item column, so
     * the table keeps the form's total width.
     */
    private function addDifferenceColumn(DOMXPath $xp): void
    {
        $grid = $this->first($xp, '/w:document/w:body/w:tbl/w:tblGrid');
        $columns = $xp->query('./w:gridCol', $grid);

        if ($columns === false || $columns->length !== 4) {
            throw new RuntimeException('The room form table does not have the expected four columns.');
        }

        $item = $columns->item(1);
        $last = $columns->item(3);

        if (! $item instanceof DOMElement || ! $last instanceof DOMElement) {
            throw new RuntimeException('The room form grid is incomplete.');
        }

        $width = RoomCountForm::COLUMN_TWIPS[4];
        $item->setAttributeNS(self::W, 'w:w', (string) (RoomCountForm::TEMPLATE_ITEM_TWIPS - $width));
        $added = $last->cloneNode(true);

        if ($added instanceof DOMElement) {
            $added->setAttributeNS(self::W, 'w:w', (string) $width);
            $grid->appendChild($added);
        }

        foreach ([1, 2] as $row) {
            $cells = $xp->query("/w:document/w:body/w:tbl/w:tr[{$row}]/w:tc");

            if ($cells === false || $cells->length < 4) {
                throw new RuntimeException('The room form table row is incomplete.');
            }

            $itemCell = $cells->item(1);
            $conditionCell = $cells->item(3);

            if (! $itemCell instanceof DOMElement || ! $conditionCell instanceof DOMElement) {
                throw new RuntimeException('The room form table row is incomplete.');
            }

            $this->setWidth($xp, $itemCell, RoomCountForm::TEMPLATE_ITEM_TWIPS - $width);

            $copy = $conditionCell->cloneNode(true);

            if ($copy instanceof DOMElement) {
                $this->setWidth($xp, $copy, $width);
                $this->setText($xp, $copy, $row === 1 ? RoomCountForm::DIFFERENCE_HEADER : '');
                $conditionCell->parentNode?->appendChild($copy);
            }
        }
    }

    private function setWidth(DOMXPath $xp, DOMElement $cell, int $twips): void
    {
        $widths = $xp->query('./w:tcPr/w:tcW', $cell);
        $tcW = $widths === false ? null : $widths->item(0);

        if ($tcW instanceof DOMElement) {
            $tcW->setAttributeNS(self::W, 'w:w', (string) $twips);
            $tcW->setAttributeNS(self::W, 'w:type', 'dxa');
        }
    }

    /** V38: the differences summary as its own paragraph, just before the responsible's line (none while unsigned). */
    private function differencesSummary(DOMXPath $xp, DOMElement $before, string $summary): void
    {
        if ($summary === '') {
            return;
        }

        $paragraph = $before->cloneNode(true);

        if (! $paragraph instanceof DOMElement) {
            return;
        }

        $this->setText($xp, $paragraph, $summary);
        $before->parentNode?->insertBefore($paragraph, $before);
    }

    /** Sets the first text node of a cell, empties the others. */
    private function setText(DOMXPath $xp, DOMElement $cell, string $value): void
    {
        $texts = $xp->query('.//w:t', $cell);

        if ($texts === false || $texts->length === 0) {
            return;
        }

        foreach ($texts as $i => $t) {
            if (! $t instanceof DOMElement) {
                continue;
            }

            $t->textContent = '';

            if ($i === 0) {
                $t->appendChild($t->ownerDocument?->createTextNode($value) ?? throw new RuntimeException('Detached node.'));
                $t->setAttribute('xml:space', 'preserve');
            }
        }
    }

    /** Appends a run (the paragraph's last run's style) carrying " value" to the paragraph. */
    private function append(DOMXPath $xp, DOMElement $paragraph, string $value): void
    {
        if ($value === '') {
            return;
        }

        $runs = $xp->query('./w:r', $paragraph);
        $last = $runs === false ? null : $runs->item($runs->length - 1);

        if (! $last instanceof DOMElement) {
            throw new RuntimeException('A room form label has no run.');
        }

        $run = $last->cloneNode(true);

        if (! $run instanceof DOMElement) {
            return;
        }

        foreach (iterator_to_array($run->childNodes) as $child) {
            if (! ($child instanceof DOMElement && $child->localName === 'rPr')) {
                $run->removeChild($child);
            }
        }

        $doc = $paragraph->ownerDocument ?? throw new RuntimeException('Detached node.');
        $t = $doc->createElementNS(self::W, 'w:t');
        $t->setAttribute('xml:space', 'preserve');
        $t->appendChild($doc->createTextNode(' '.$value));
        $run->appendChild($t);
        $paragraph->appendChild($run);
    }

    private function paragraphWith(DOMXPath $xp, DOMElement $body, string $label): DOMElement
    {
        foreach ($xp->query('./w:p', $body) ?: [] as $p) {
            if ($p instanceof DOMElement && str_contains($p->textContent, $label)) {
                return $p;
            }
        }

        throw new RuntimeException("The room form template has no \"{$label}\" line.");
    }

    private function first(DOMXPath $xp, string $query): DOMElement
    {
        $node = ($xp->query($query) ?: null)?->item(0);

        if (! $node instanceof DOMElement) {
            throw new RuntimeException("The room form template has no {$query}.");
        }

        return $node;
    }
}
