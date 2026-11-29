<?php

declare(strict_types=1);

namespace Modules\Custody\Actions;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Custody\Enums\CountStatus;
use Modules\Custody\Enums\CustodyCondition;
use Modules\Custody\Models\InventoryCount;
use Modules\Custody\Models\InventoryCountFile;
use Modules\Custody\Models\InventoryCountLine;
use Modules\Custody\Services\CountSheet\CountSheetReader;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;
use Modules\Store\Services\Decimal;
use Modules\Store\Services\Import\ImportText;

/**
 * V49: fills an OPEN count from a free-form file (Excel, Word or PDF) the counter made, and keeps the file as evidence.
 *
 * Each file row names an item and a counted quantity (and optionally a condition and a note). A row is matched to the
 * count's line of the same item: by exact name (Arabic or English), then by the letter-folded name. Rows of the same
 * item take the item's lines in order. In a ROOM count a record split by condition may be listed as several rows
 * ("2 جديد" and "1 تالف") or as one mixed condition ("2 جديد + 1 تالف"): they become the line's `conditions`.
 *
 * The count stays OPEN: the counter reviews the filled lines and submits as usual (a room count is still signed with the
 * password). Rows that match nothing never invent a line: they are listed back, with the lines the file did not mention.
 * Nothing is saved (no lines, no file) when not a single row matched.
 */
final readonly class ImportInventoryCountFile
{
    public const string DIRECTORY = 'inventory-count-files';

    private const array ROOM_CONDITIONS = [
        'جديد' => CustodyCondition::New, 'جديده' => CustodyCondition::New, 'new' => CustodyCondition::New,
        'مستعمل' => CustodyCondition::Used, 'مستعمله' => CustodyCondition::Used, 'used' => CustodyCondition::Used,
        'تالف' => CustodyCondition::Damaged, 'تالفه' => CustodyCondition::Damaged, 'damaged' => CustodyCondition::Damaged,
    ];

    private const array DEPARTMENT_CONDITIONS = [
        'جيد' => 'good', 'جيده' => 'good', 'صالح' => 'good', 'سليم' => 'good', 'good' => 'good', 'جديد' => 'good', 'مستعمل' => 'good', 'new' => 'good', 'used' => 'good',
        'تالف' => 'damaged', 'تالفه' => 'damaged', 'damaged' => 'damaged',
    ];

    public function __construct(
        private CountSheetReader $reader,
        private SaveInventoryCountLines $save,
        private AuditLogger $audit,
    ) {}

    /**
     * @return array{count: InventoryCount, report: array{file: array{id: string, name: string, format: string}, rows_read: int, rows_matched: int, unmatched: list<array{row: int, item: string, reason: string, message: string}>, warnings: list<array{row: int, item: string, reason: string, message: string}>, not_in_file: list<string>}}
     */
    public function handle(InventoryCount $count, User $user, UploadedFile $file): array
    {
        if ($count->status !== CountStatus::Open) {
            throw ValidationException::withMessages(['count' => __('custody.count_not_open')]);
        }

        $path = $file->getRealPath();

        if ($path === false) {
            throw ValidationException::withMessages(['file' => __('custody.count_file.unreadable')]);
        }

        $format = $this->reader->detect($path);
        $rows = $this->reader->read($path, $format);
        $room = $count->room_id !== null;
        $lines = $count->lines()->with('record.item')->get();

        $plan = $this->plan($rows, $lines, $room);

        if ($plan['assigned'] === []) {
            throw ValidationException::withMessages(['file' => __('custody.count_file.nothing_matched')]);
        }

        $fileId = Str::uuid7()->toString();
        $stored = Storage::disk('local')->putFileAs(self::DIRECTORY, $file, "{$fileId}.{$format}");

        if ($stored === false) {
            throw ValidationException::withMessages(['file' => __('custody.count_file.not_stored')]);
        }

        $matched = array_sum(array_map(fn (array $a): int => count($a['rows']), $plan['assigned']));

        try {
            $record = DB::transaction(function () use ($count, $user, $file, $fileId, $stored, $format, $rows, $matched, $plan): InventoryCountFile {
                $this->save->handle($count, array_map(fn (array $a): array => $a['line'], array_values($plan['assigned'])));

                $record = new InventoryCountFile;
                $record->id = $fileId;
                $record->fill([
                    'inventory_count_id' => $count->id,
                    'uploaded_by_user_id' => $user->id,
                    'file_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                    'file_path' => $stored,
                    'format' => $format,
                    'file_size' => (int) $file->getSize(),
                    'rows_read' => count($rows),
                    'rows_matched' => $matched,
                ])->save();

                $this->audit->record(AuditAction::Updated, $count, meta: [
                    'operation' => 'count_file_imported', 'file' => $record->file_name, 'format' => $format,
                    'rows_read' => count($rows), 'rows_matched' => $matched,
                ], actorUserId: $user->id);

                return $record;
            });
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($stored); // nothing saved: no orphan file

            throw $e;
        }

        $mentioned = array_keys($plan['assigned']);
        /** @var list<string> $notInFile */
        $notInFile = $lines->reject(fn (InventoryCountLine $l): bool => in_array($l->id, $mentioned, true))
            ->map(fn (InventoryCountLine $l): string => $l->record->item->name)->unique()->values()->all();

        return [
            'count' => $count->load(['department', 'room', 'signedBy', 'lines.record.item', 'files']),
            'report' => [
                'file' => ['id' => $record->id, 'name' => $record->file_name, 'format' => $format],
                'rows_read' => count($rows),
                'rows_matched' => $matched,
                'unmatched' => $plan['unmatched'],
                'warnings' => $plan['warnings'],
                'not_in_file' => $notInFile,
            ],
        ];
    }

    /**
     * @param  list<array{row: int, item: string, quantity: string, condition: string, note: string}>  $rows
     * @param  iterable<InventoryCountLine>  $lines
     * @return array{assigned: array<string, array{rows: list<int>, line: array{id: string, counted_quantity: string, condition: string|null, conditions: list<array{condition: string, quantity: string}>|null, note: string|null}}>, unmatched: list<array{row: int, item: string, reason: string, message: string}>, warnings: list<array{row: int, item: string, reason: string, message: string}>}
     */
    private function plan(array $rows, iterable $lines, bool $room): array
    {
        $exact = [];
        $folded = [];

        foreach ($lines as $line) {
            foreach ([$line->record->item->name_ar, $line->record->item->name_en] as $name) {
                if ($name === null || ImportText::key($name) === '') {
                    continue;
                }

                $exact[ImportText::key($name)][] = $line->id;
                $folded[ImportText::folded($name)][] = $line->id;
            }
        }

        /** @var array<string, array<int, array{row: array{row: int, item: string, quantity: string, condition: string, note: string}, quantity: string, condition: string|null, parts: list<array{condition: string, quantity: string}>|null}>> $byLine */
        $byLine = [];
        $byKey = [];
        /** @var list<array{row: int, item: string, reason: string, message: string}> $unmatched */
        $unmatched = [];
        /** @var list<array{row: int, item: string, reason: string, message: string}> $warnings */
        $warnings = [];
        $fail = function (array &$into, array $row, string $reason): void {
            $into[] = ['row' => $row['row'], 'item' => $row['item'], 'reason' => $reason, 'message' => __("custody.count_file.reasons.{$reason}")];
        };

        foreach ($rows as $row) {
            $quantity = ImportText::decimal($row['quantity']);

            if ($row['item'] === '' || $quantity === false || $quantity === null) {
                $fail($unmatched, $row, $row['item'] === '' ? 'item_missing' : 'quantity_invalid');

                continue;
            }

            $ids = $exact[ImportText::key($row['item'])] ?? $folded[ImportText::folded($row['item'])] ?? [];
            $ids = array_values(array_unique($ids));

            if ($ids === []) {
                $fail($unmatched, $row, 'item_not_found');

                continue;
            }

            $condition = $this->condition($row['condition'], $quantity, $room);

            if ($condition === false) {
                $fail($warnings, $row, 'condition_unknown');
                $condition = ['single' => null, 'parts' => null];
            }

            $free = array_values(array_filter($ids, fn (string $id): bool => ! isset($byLine[$id])));

            if ($free !== []) {
                $byLine[$free[0]][] = ['row' => $row, 'quantity' => $quantity, 'condition' => $condition['single'], 'parts' => $condition['parts']];
                $byKey[ImportText::folded($row['item'])] = $free[0];

                continue;
            }

            // Every line of this item is taken: a room record split by condition may be listed again as another row.
            $target = $room ? ($byKey[ImportText::folded($row['item'])] ?? null) : null;

            if ($target === null || $condition['single'] === null && $condition['parts'] === null) {
                $fail($unmatched, $row, 'duplicate_item');

                continue;
            }

            $byLine[$target][] = ['row' => $row, 'quantity' => $quantity, 'condition' => $condition['single'], 'parts' => $condition['parts']];
        }

        $assigned = [];

        foreach ($byLine as $lineId => $entries) {
            $built = $this->build($lineId, $entries);

            if ($built === null) {
                foreach (array_slice($entries, 1) as $entry) {
                    $fail($unmatched, $entry['row'], 'conditions_conflict');
                }

                $built = $this->build($lineId, [$entries[0]]);
                $entries = [$entries[0]];
            }

            if ($built === null) {
                $fail($unmatched, $entries[0]['row'], 'conditions_conflict');

                continue;
            }

            $assigned[$lineId] = ['rows' => array_values(array_map(fn (array $e): int => $e['row']['row'], $entries)), 'line' => $built];
        }

        return ['assigned' => $assigned, 'unmatched' => array_values($unmatched), 'warnings' => array_values($warnings)];
    }

    /**
     * One line's save data from its row(s): a single plain row, or the split of a room record by condition.
     *
     * @param  array<int, array{row: array{row: int, item: string, quantity: string, condition: string, note: string}, quantity: string, condition: string|null, parts: list<array{condition: string, quantity: string}>|null}>  $entries
     * @return array{id: string, counted_quantity: string, condition: string|null, conditions: list<array{condition: string, quantity: string}>|null, note: string|null}|null
     */
    private function build(string $lineId, array $entries): ?array
    {
        $note = $entries[0]['row']['note'] !== '' ? mb_substr($entries[0]['row']['note'], 0, 1000) : null;

        if (count($entries) === 1 && $entries[0]['parts'] === null) {
            return ['id' => $lineId, 'counted_quantity' => $entries[0]['quantity'], 'condition' => $entries[0]['condition'], 'conditions' => null, 'note' => $note];
        }

        $parts = [];

        foreach ($entries as $entry) {
            foreach ($entry['parts'] ?? [['condition' => $entry['condition'], 'quantity' => $entry['quantity']]] as $part) {
                if ($part['condition'] === null || Decimal::cmp($part['quantity'], '0') <= 0) {
                    return null;
                }

                $parts[] = $part;
            }
        }

        $conditions = array_column($parts, 'condition');

        if (count($parts) < 2 || count($parts) > 10 || count(array_unique($conditions)) !== count($conditions)) {
            return count($parts) === 1 ? ['id' => $lineId, 'counted_quantity' => $parts[0]['quantity'], 'condition' => $parts[0]['condition'], 'conditions' => null, 'note' => $note] : null;
        }

        $sum = array_reduce($parts, fn (string $carry, array $p): string => Decimal::add($carry, $p['quantity']), '0');

        return ['id' => $lineId, 'counted_quantity' => $sum, 'condition' => null, 'conditions' => $parts, 'note' => $note];
    }

    /**
     * The condition cell: empty → none (the recorded one stays); one word → that condition; a room count also reads a
     * mixed cell ("2 جديد + 1 تالف") whose parts add up to the quantity. False when it cannot be read.
     *
     * @return array{single: string|null, parts: list<array{condition: string, quantity: string}>|null}|false
     */
    private function condition(string $text, string $quantity, bool $room): array|false
    {
        $text = ImportText::key($text);

        if ($text === '') {
            return ['single' => null, 'parts' => null];
        }

        $word = fn (string $w): ?string => $room
            ? (self::ROOM_CONDITIONS[strtr($w, ['ة' => 'ه'])] ?? self::ROOM_CONDITIONS[ImportText::folded($w)] ?? null)?->value
            : (self::DEPARTMENT_CONDITIONS[strtr($w, ['ة' => 'ه'])] ?? self::DEPARTMENT_CONDITIONS[ImportText::folded($w)] ?? null);

        if (($single = $word($text)) !== null) {
            return ['single' => $single, 'parts' => null];
        }

        if (! $room) {
            return false;
        }

        $parts = [];

        foreach (preg_split('/\s*[+،,\/]\s*/u', $text) ?: [] as $part) {
            if (preg_match('/^(?:(?<a>[\d٠-٩.]+)\s*)?(?<word>[^\d٠-٩.\s]+)(?:\s*(?<b>[\d٠-٩.]+))?$/u', $part, $m) !== 1) {
                return false;
            }

            $number = ImportText::decimal($m['a'] !== '' ? $m['a'] : ($m['b'] ?? ''));
            $kind = $word($m['word']);

            if ($kind === null || $number === false || $number === null) {
                return false;
            }

            $parts[] = ['condition' => $kind, 'quantity' => $number];
        }

        $sum = array_reduce($parts, fn (string $carry, array $p): string => Decimal::add($carry, $p['quantity']), '0');

        return count($parts) >= 2 && Decimal::cmp($sum, $quantity) === 0 ? ['single' => null, 'parts' => $parts] : false;
    }
}
