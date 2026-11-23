<?php

declare(strict_types=1);

namespace Modules\Store\Services\Import;

use Modules\Exports\Services\RoomInventorySource;
use Modules\Exports\Services\StoreWorkbookSource;
use Modules\Exports\Services\XlsxExportWriter;
use Modules\Store\Enums\StoreImportTemplate;

/**
 * Blank import workbooks (owner request): the exact layouts the parsers read, with no data. Store: the two sheets with
 * every header (the optional columns included); rooms: one sheet laid out like the paper form (title, room, date, the
 * table header, the responsible), to be copied once per room. Written by the export writers, so a re-upload of the
 * blank file previews with no rows and no errors.
 */
final readonly class ImportTemplate
{
    public const string ROOM_SHEET = 'غرفة 1';

    public function __construct(private XlsxExportWriter $writer) {}

    /** Writes the blank workbook to $path; returns the download file name. */
    public function write(StoreImportTemplate $template, string $path): string
    {
        if ($template === StoreImportTemplate::Rooms) {
            $this->writer->writeForms([self::ROOM_SHEET => [
                [RoomInventorySource::TITLE],
                [RoomInventorySource::ROOM_LABEL, null],
                [RoomInventorySource::DATE_LABEL, null],
                RoomInventorySource::HEADERS,
                [RoomInventorySource::RESPONSIBLE_LABEL, null],
            ]], $path, RoomInventorySource::TITLE);

            return 'room-inventory-template.xlsx';
        }

        $this->writer->writeSheets([
            StoreWorkbookSource::ITEMS => ['headers' => StoreWorkbookSource::ITEM_HEADERS, 'rows' => []],
            StoreWorkbookSource::HANDOVERS => ['headers' => StoreWorkbookSource::HANDOVER_HEADERS, 'rows' => []],
        ], $path, StoreWorkbookSource::ITEMS);

        return 'store-workbook-template.xlsx';
    }
}
