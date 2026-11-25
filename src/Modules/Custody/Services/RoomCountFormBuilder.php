<?php

declare(strict_types=1);

namespace Modules\Custody\Services;

use Modules\Custody\Models\InventoryCount;
use Modules\Custody\Models\InventoryCountLine;
use Modules\Store\Services\Decimal;

/**
 * A room count as the paper form (the room inventory form layout): "room / department", the count date, one numbered row per count line
 * (a split record is several lines, one per condition), the serial printed in the item cell "(S/N …)". Once signed,
 * the counted quantities and conditions, the responsible's name, the signature (name + signing time) and the signing
 * date; while unsigned, the items only (quantity, condition, name and signature empty).
 */
final class RoomCountFormBuilder
{
    private const array CONDITIONS = ['new' => 'جديد', 'used' => 'مستعمل', 'damaged' => 'تالف'];

    public function __construct(private RoomCountDifferences $differences) {}

    public function build(InventoryCount $count): RoomCountForm
    {
        $count->loadMissing(['room.department', 'signedBy', 'lines.record.item', 'lines.record.unit']);
        $room = $count->room;
        $timezone = config()->string('app.timezone');
        $signedAt = $count->signed_at?->copy()->setTimezone($timezone);
        $signer = $signedAt === null ? null : $count->signedBy;
        $rows = [];
        // V38: once signed, each record's difference (counted − expected, and a condition change) on its first line.
        $perRecord = $signer === null ? [] : $this->differences->perRecord($count);
        $shown = [];

        foreach ($count->lines as $line) {
            $difference = '';

            if (isset($perRecord[$line->custody_record_id]) && ! isset($shown[$line->custody_record_id])) {
                $shown[$line->custody_record_id] = true;
                $difference = self::difference($perRecord[$line->custody_record_id]);
            }

            $rows[] = [
                'item' => $this->item($line),
                'quantity' => $signer === null || $line->counted_quantity === null ? '' : Decimal::display($line->counted_quantity),
                'condition' => $signer === null ? '' : (self::CONDITIONS[$line->condition ?? ''] ?? ''),
                'difference' => $difference,
            ];
        }

        $differing = count(array_filter($perRecord, fn (array $r): bool => $r['quantity_differs'] || $r['condition_differs']));

        return new RoomCountForm(
            room: $room === null ? $count->department->name_ar : $room->name_ar.' / '.$room->department->name_ar,
            countDate: $count->due_on->toDateString(),
            rows: $rows,
            responsible: $signer->full_name_ar ?? '',
            signature: $signer === null ? '' : $signer->full_name_ar.' — '.$signedAt->format('Y-m-d H:i'),
            signedDate: $signedAt?->toDateString() ?? '',
            differences: $signer === null ? '' : ($differing === 0 ? 'لا توجد فروقات بين الجرد والسجلات.' : 'عدد المواد التي فيها فروقات: '.$differing.' (تُسجَّل فقط ولا يتغير المخزون ولا العهد).'),
        );
    }

    /**
     * "+1" / "−2" for a quantity difference, "تغيّرت الحالة" for a condition change, both when both; "—" when none.
     *
     * @param  array{expected: string, counted: string, quantity_differs: bool, condition_differs: bool}  $record
     */
    private static function difference(array $record): string
    {
        $parts = [];

        if ($record['quantity_differs']) {
            $delta = Decimal::sub($record['counted'], $record['expected']);
            $parts[] = (Decimal::cmp($delta, '0') > 0 ? '+' : '').Decimal::display($delta);
        }

        if ($record['condition_differs']) {
            $parts[] = 'تغيّرت الحالة';
        }

        return $parts === [] ? '—' : implode('، ', $parts);
    }

    private function item(InventoryCountLine $line): string
    {
        $record = $line->record;
        $serial = $record->serial ?? $record->unit?->serial_number;

        return $record->item->name_ar.($serial !== null && $serial !== '' ? " (S/N {$serial})" : '');
    }
}
