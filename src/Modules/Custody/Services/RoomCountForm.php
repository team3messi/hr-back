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
    public const array HEADERS = ['ت', 'اسم المادة أو الغرض', 'العدد', 'الحالة'];

    public const string RESPONSIBLE_LABEL = 'اسم مسؤول الغرفة :';

    public const string SIGNATURE_LABEL = 'التوقيع :';

    public const string SIGNED_DATE_LABEL = 'التاريخ :';

    /** Column widths of the company form, in twips (ت · item · count · condition). */
    public const array COLUMN_TWIPS = [684, 5420, 1312, 1825];

    /**
     * @param  list<array{item: string, quantity: string, condition: string}>  $rows  one per line, in order (numbered when printed)
     */
    public function __construct(
        public string $room,
        public string $countDate,
        public array $rows,
        public string $responsible,
        public string $signature,
        public string $signedDate,
    ) {}
}
