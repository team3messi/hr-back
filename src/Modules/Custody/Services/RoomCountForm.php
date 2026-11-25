<?php

declare(strict_types=1);

namespace Modules\Custody\Services;

/**
 * The content of the paper form "استمارة جرد محتويات الغرفة" (the room inventory form layout), as plain text values: what both outputs
 * (PDF, Word) print. Values are raw text; each renderer escapes them for its own format.
 */
final readonly class RoomCountForm
{
    public const string TITLE = 'استمارة جرد محتويات الغرفة';

    public const string ROOM_LABEL = 'اسم الغرفة  / او القسم :';

    public const string DATE_LABEL = 'تاريخ الجرد:';

    /** @var list<string> */
    public const array HEADERS = ['ت', 'اسم المادة أو الغرض', 'العدد', 'الحالة', 'الفرق'];

    public const string RESPONSIBLE_LABEL = 'اسم مسؤول الغرفة :';

    public const string SIGNATURE_LABEL = 'التوقيع :';

    public const string SIGNED_DATE_LABEL = 'التاريخ :';

    /** V38: the differences column's header (added to the company form; its width is taken from the item column). */
    public const string DIFFERENCE_HEADER = 'الفرق';

    /** Column widths, in twips (ت · item · count · condition · difference); the company form's total width. */
    public const array COLUMN_TWIPS = [684, 4320, 1312, 1825, 1100];

    /** The item column of the company template, before the differences column took its share. */
    public const int TEMPLATE_ITEM_TWIPS = 5420;

    /**
     * @param  list<array{item: string, quantity: string, condition: string, difference: string}>  $rows  one per line, in order (numbered when printed)
     * @param  string  $differences  V38: the differences summary under the table (empty while unsigned)
     */
    public function __construct(
        public string $room,
        public string $countDate,
        public array $rows,
        public string $responsible,
        public string $signature,
        public string $signedDate,
        public string $differences = '',
    ) {}
}
