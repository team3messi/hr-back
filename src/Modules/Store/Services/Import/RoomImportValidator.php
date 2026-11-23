<?php

declare(strict_types=1);

namespace Modules\Store\Services\Import;

use Illuminate\Support\Collection;
use Modules\Custody\Enums\CustodyCondition;
use Modules\Custody\Models\Room;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;
use Modules\Store\Enums\StoreImportRowStatus;
use Modules\Store\Enums\StoreItemKind;
use Modules\Store\Enums\StoreUnit;
use Modules\Store\Models\StoreImport;
use Modules\Store\Models\StoreImportRow;
use Modules\Store\Models\StoreItem;
use Modules\Store\Services\Decimal;

/**
 * The room inventory import rules (ROOMS_PLAN R10 + the lead's pins), on the stored rows + choices against the CURRENT
 * database. Per sheet, the ROOM row: the form's labels must be there; the room text matches exactly ONE ACTIVE room
 * (name_ar / name_en / code); a department-only or unknown text needs a choice ({sheet, room_id}); rooms are never
 * created; the room needs an active receiver (its responsible / follower / head) who is not the importer; the
 * responsible's name on the form is informational (mismatch = warning). Per LINE: item, quantity, condition (جديد /
 * مستعمل / تالف or new / used / damaged; empty = error; "1مستعمل+1جديد" split), optional serial and notes.
 */
final class RoomImportValidator
{
    private const array CONDITIONS = [
        'جديد' => CustodyCondition::New, 'جديده' => CustodyCondition::New, 'new' => CustodyCondition::New,
        'مستعمل' => CustodyCondition::Used, 'مستعمله' => CustodyCondition::Used, 'used' => CustodyCondition::Used,
        'تالف' => CustodyCondition::Damaged, 'تالفه' => CustodyCondition::Damaged, 'damaged' => CustodyCondition::Damaged,
    ];

    public function preview(StoreImport $import): void
    {
        $this->run($import);
    }

    public function plan(StoreImport $import): RoomImportPlan
    {
        [$sheets] = $this->run($import);
        $errors = [];
        $rooms = [];

        foreach ($sheets as $sheet) {
            $blocked = false;

            foreach ([$sheet['room'], ...$sheet['lines']] as $outcome) {
                if ($outcome->status()->blocks()) {
                    $blocked = true;
                    $first = collect($outcome->messages)->first(fn (array $m): bool => in_array($m['level'], ['error', 'needs_choice'], true));
                    $code = is_array($first) ? $first['code'] : 'needs_choice';
                    $params = is_array($first) ? $first['params'] : [];
                    $errors[] = new ImportRowError($outcome->row->sheet, $outcome->row->row, $code, $params, StoreImportValidator::message($code, $params));
                }
            }

            $lines = [];

            foreach ($sheet['lines'] as $line) {
                if (! $line->skipped) {
                    array_push($lines, ...$sheet['planned'][$line->row->row] ?? []);
                }
            }

            if (! $blocked && ! $sheet['room']->skipped && $sheet['target'] instanceof Room && $lines !== []) {
                $rooms[] = new PlannedRoom($sheet['room']->row->sheet, $sheet['target'], $lines);
            }
        }

        return new RoomImportPlan($errors, $rooms);
    }

    /**
     * @return array{0: list<array{room: RowOutcome, target: Room|null, lines: list<RowOutcome>, planned: array<int, list<array{item_id: string|null, item_name: string|null, quantity: string, condition: CustodyCondition, serial: string|null, notes: string|null}>>}>}
     */
    private function run(StoreImport $import): array
    {
        $importer = $import->uploader()->value('employee_id');
        $rooms = Room::query()->where('is_active', true)->get();
        $items = StoreItem::query()->where('is_active', true)->get();
        $sheets = [];

        foreach ($import->rows()->get()->groupBy('sheet') as $rows) {
            $room = null;
            $lines = [];

            foreach ($rows->sortBy('row') as $row) {
                if (($row->data['_kind'] ?? null) === RoomWorkbookParser::ROOM_KIND) {
                    $room = new RowOutcome($row);
                } else {
                    $lines[] = new RowOutcome($row);
                }
            }

            if ($room === null) {
                continue;
            }

            $target = $this->room($room, $rooms, is_string($importer) ? $importer : null);
            $planned = [];

            foreach ($lines as $line) {
                if ($room->skipped || ($line->row->choice['skip'] ?? false) === true) {
                    $line->skip('skipped_by_choice');

                    continue;
                }

                $planned[$line->row->row] = $this->line($line, $items);
            }

            $sheets[] = ['room' => $room, 'target' => $target, 'lines' => $lines, 'planned' => $planned];
        }

        $this->save($import, $sheets);

        return [$sheets];
    }

    /** @param  Collection<int, Room>  $rooms */
    private function room(RowOutcome $o, Collection $rooms, ?string $importer): ?Room
    {
        $data = $o->row->data;
        $choice = $o->row->choice ?? [];

        if (($choice['skip'] ?? false) === true) {
            $o->skip('skipped_by_choice');

            return null;
        }

        $missing = is_array($data['_missing'] ?? null) ? $data['_missing'] : [];

        if ($missing !== []) {
            $o->error('form_labels_missing', ['field' => implode('، ', array_map(fn (mixed $f): string => __('store_import.fields.'.(is_string($f) ? $f : 'value')), $missing))]);

            return null;
        }

        $text = ImportText::clean($data['room'] ?? null);
        $room = null;

        if (is_string($choice['room_id'] ?? null)) {
            $room = $rooms->first(fn (Room $r): bool => $r->id === $choice['room_id']);

            if ($room === null) {
                $o->error('invalid_choice');

                return null;
            }
        } else {
            $key = ImportText::key($text);
            $matches = $key === '' ? collect() : $rooms->filter(fn (Room $r): bool => in_array($key, array_filter([
                ImportText::key($r->name_ar), ImportText::key($r->name_en), ImportText::key($r->code),
            ]), true))->values();

            if ($matches->count() !== 1) {
                $department = $key !== '' && Department::query()->where('is_active', true)->get(['name_ar', 'name_en', 'code'])
                    ->contains(fn (Department $d): bool => in_array($key, array_filter([ImportText::key($d->name_ar), ImportText::key($d->name_en), ImportText::key($d->code)]), true));
                $o->choice($matches->count() > 1 ? 'room_ambiguous' : ($department ? 'room_department_only' : 'room_unknown'), ['room' => $text]);

                return null;
            }

            $room = $matches->first();
        }

        if (! $room instanceof Room) {
            return null;
        }

        $receiverId = $room->responsibleEmployeeId();
        $receiver = $receiverId === null ? null : Employee::query()->whereKey($receiverId)->where('status', EmployeeStatus::Active)->first();

        if (! $receiver instanceof Employee) {
            $o->error('room_without_responsible', ['room' => $room->name_ar]);

            return $room;
        }

        if ($importer !== null && strtolower($importer) === strtolower($receiver->id)) {
            $o->error('self_handover');
        }

        $named = ImportText::key($data['responsible'] ?? null);

        if ($named !== '' && ! in_array($named, array_filter([ImportText::key($receiver->full_name_ar), ImportText::key($receiver->full_name_en)]), true)) {
            $o->warning('responsible_mismatch', ['responsible' => $receiver->full_name_ar]); // R10 (4): informational only
        }

        $date = ImportText::date($data['date'] ?? null);

        if ($date === false || ($date !== null && $date->isFuture())) {
            $o->warning('count_date_invalid');
        }

        return $room;
    }

    /**
     * @param  Collection<int, StoreItem>  $items
     * @return list<array{item_id: string|null, item_name: string|null, quantity: string, condition: CustodyCondition, serial: string|null, notes: string|null}>
     */
    private function line(RowOutcome $o, Collection $items): array
    {
        $data = $o->row->data;

        foreach (is_array($data['_formula'] ?? null) ? $data['_formula'] : [] as $field) {
            $o->error('formula_without_value', ['field' => __('store_import.fields.'.(is_string($field) ? $field : 'value'))]);
        }

        $name = ImportText::clean($data['name'] ?? null);
        $itemId = null;
        $unit = StoreUnit::Piece;

        if ($name === '') {
            $o->error('missing_name');
        } else {
            $key = ImportText::key($name);
            $matches = $items->filter(fn (StoreItem $i): bool => in_array($key, array_filter([ImportText::key($i->name_ar), ImportText::key($i->name_en)]), true));
            $returnable = $matches->filter(fn (StoreItem $i): bool => $i->kind === StoreItemKind::Returnable)->values();

            if ($returnable->count() > 1) {
                $o->error('ambiguous_item', ['name' => $name]);
            } elseif ($returnable->count() === 1) {
                $item = $returnable->first();
                $itemId = $item?->id;
                $unit = $item->unit ?? StoreUnit::Piece;
            } elseif ($matches->isNotEmpty()) {
                $o->error('registration_not_returnable', ['name' => $name]);
            } elseif (ImportText::isUnsafe($name)) {
                $o->error('unsafe_text', ['field' => __('store_import.fields.name')]);
            } else {
                $o->info('new_item', ['name' => $name]);
            }
        }

        $serial = $this->text($o, 'serial');
        $notes = $this->text($o, 'notes');
        $parts = $this->conditions($o, $data['condition'] ?? null, $data['quantity'] ?? null, $unit);

        if ($o->hasErrors()) {
            return [];
        }

        return array_map(fn (array $part): array => [
            'item_id' => $itemId,
            'item_name' => $itemId === null ? $name : null,
            'quantity' => $part[0],
            'condition' => $part[1],
            'serial' => $serial,
            'notes' => $notes,
        ], $parts);
    }

    /**
     * The quantity per condition: one condition takes العدد; a mixed one ("1مستعمل+1جديد") must add up to it.
     *
     * @return list<array{0: string, 1: CustodyCondition}>
     */
    private function conditions(RowOutcome $o, mixed $condition, mixed $quantity, StoreUnit $unit): array
    {
        $total = ImportText::decimal($quantity);
        $text = ImportText::key($condition);

        if ($total === false || ($total !== null && Decimal::cmp($total, '0') <= 0)) {
            $o->error('quantity_invalid', ['field' => __('store_import.fields.quantity')]);

            return [];
        }

        if ($text === '') {
            $o->error('condition_missing');

            return [];
        }

        $parts = preg_split('/\s*[+،,\/]\s*/u', $text) ?: [];
        $result = [];

        foreach ($parts as $part) {
            if (preg_match('/^(?:(?<a>[\d٠-٩.]+)\s*)?(?<word>[^\d٠-٩.\s]+)(?:\s*(?<b>[\d٠-٩.]+))?$/u', $part, $m) !== 1) {
                $o->error('condition_invalid', ['condition' => ImportText::clean($condition)]);

                return [];
            }

            $word = strtr($m['word'], ['ة' => 'ه']);
            $kind = self::CONDITIONS[$word] ?? self::CONDITIONS[ImportText::folded($word)] ?? null;
            $count = $m['a'] !== '' ? ImportText::decimal($m['a']) : (($m['b'] ?? '') !== '' ? ImportText::decimal($m['b']) : null);

            if ($kind === null || $count === false) {
                $o->error('condition_invalid', ['condition' => ImportText::clean($condition)]);

                return [];
            }

            $result[] = [$count, $kind];
        }

        if (count($result) === 1 && $result[0][0] === null) {
            if ($total === null) {
                $o->error('quantity_invalid', ['field' => __('store_import.fields.quantity')]);

                return [];
            }

            $result[0][0] = $total;
        }

        $sum = '0';
        $final = [];

        foreach ($result as [$count, $kind]) {
            if ($count === null || Decimal::cmp($count, '0') <= 0) {
                $o->error('condition_invalid', ['condition' => ImportText::clean($condition)]);

                return [];
            }

            if (! $unit->allowsFractions() && ! ImportText::isWhole($count)) {
                $o->error('quantity_whole', ['unit' => __('store.units.'.$unit->value)]);

                return [];
            }

            $sum = Decimal::add($sum, $count);
            $final[] = [$count, $kind];
        }

        if ($total !== null && Decimal::cmp($sum, $total) !== 0) {
            $o->error('condition_split_mismatch', ['available' => Decimal::display($total)]);

            return [];
        }

        if (count($final) > 1) {
            $o->info('condition_split', ['rows' => (string) count($final)]);
        }

        return $final;
    }

    private function text(RowOutcome $o, string $field): ?string
    {
        $text = ImportText::clean($o->row->data[$field] ?? null);

        if ($text === '') {
            return null;
        }

        if (ImportText::isUnsafe($text)) {
            $o->error('unsafe_text', ['field' => __('store_import.fields.'.$field)]);

            return null;
        }

        return mb_substr($text, 0, $field === 'serial' ? 100 : 2000);
    }

    /** @param  list<array{room: RowOutcome, target: Room|null, lines: list<RowOutcome>, planned: array<int, mixed>}>  $sheets */
    private function save(StoreImport $import, array $sheets): void
    {
        $summary = [];

        foreach ($sheets as $sheet) {
            $counts = ['total' => 0] + array_fill_keys(array_map(fn (StoreImportRowStatus $s): string => $s->value, StoreImportRowStatus::cases()), 0);

            foreach ([$sheet['room'], ...$sheet['lines']] as $o) {
                $counts['total']++;
                $counts[$o->status()->value]++;
                $this->saveRow($o->row, $o);
            }

            $summary[$sheet['room']->row->sheet] = $counts;
        }

        $import->forceFill(['summary' => $summary])->save();
    }

    private function saveRow(StoreImportRow $row, RowOutcome $o): void
    {
        $row->forceFill(['status' => $o->status(), 'messages' => $o->storedMessages(), 'candidates' => null]);

        if ($row->isDirty()) {
            $row->save();
        }
    }
}
