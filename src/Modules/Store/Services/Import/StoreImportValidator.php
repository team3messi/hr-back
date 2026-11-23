<?php

declare(strict_types=1);

namespace Modules\Store\Services\Import;

use Carbon\CarbonImmutable;
use Modules\Store\Enums\RecipientType;
use Modules\Store\Enums\StoreImportRowStatus;
use Modules\Store\Enums\StoreImportSheet;
use Modules\Store\Enums\StoreItemKind;
use Modules\Store\Enums\StoreUnit;
use Modules\Store\Models\StoreImport;
use Modules\Store\Models\StoreImportRow;
use Modules\Store\Services\Decimal;

/**
 * The store-workbook rules (docs/STORE_IMPORT_PLAN.md D1, D2, D5, D6, D7, D9), run on the stored rows + the uploader's
 * choices against the CURRENT database. preview() saves each row's status / messages / candidates and the summary;
 * plan() does the same and returns what to apply (the confirm calls it inside its transaction, after locking the items).
 */
final class StoreImportValidator
{
    /** The category of a new item with none in the file. */
    public const string DEFAULT_CATEGORY = 'عام';

    public function preview(StoreImport $import): void
    {
        $this->run($import);
    }

    public function plan(StoreImport $import): ImportPlan
    {
        [$items, $handovers] = $this->run($import);
        $errors = [];
        $plannedItems = [];
        $plannedHandovers = [];

        foreach ([...$items, ...$handovers] as $outcome) {
            if ($outcome->status()->blocks()) {
                $first = collect($outcome->messages)->first(fn (array $m): bool => in_array($m['level'], ['error', 'needs_choice'], true));
                $code = is_array($first) ? $first['code'] : 'needs_choice';
                $params = is_array($first) ? $first['params'] : [];
                $errors[] = new ImportRowError($outcome->row->sheet, $outcome->row->row, $code, $params, self::message($code, $params));
            }
        }

        foreach ($items as $o) {
            if ($o->status()->blocks() || $o->skipped) {
                continue;
            }

            $plannedItems[] = new PlannedItem(
                row: $o->row->row,
                existingItemId: $o->existing?->id,
                nameAr: ImportText::clean($o->row->data['name'] ?? null),
                categoryName: $o->categoryName,
                unit: $o->unit,
                kind: $o->kind,
                trackSerials: $o->trackSerials,
                minStock: $o->minStock,
                notes: $o->notes,
                openingQuantity: $o->openingQuantity,
                openingOn: $o->openingOn,
            );
        }

        foreach ($this->byDate($handovers) as $o) {
            if ($o->status()->blocks() || $o->skipped || $o->quantity === null || $o->date === null || $o->recipientType === null || $o->recipientId === null || $o->receivedBy === null) {
                continue;
            }

            $plannedHandovers[] = new PlannedHandover(
                row: $o->row->row,
                itemId: $o->itemId,
                itemRow: $o->itemRow,
                quantity: $o->quantity,
                date: $o->date,
                recipientType: $o->recipientType,
                recipientId: $o->recipientId,
                receivedByEmployeeId: $o->receivedBy,
                notes: $o->notes,
            );
        }

        return new ImportPlan($errors, $plannedItems, $plannedHandovers);
    }

    /**
     * The translated text of a row message (in the request language).
     *
     * @param  array<string, string|int>  $params
     */
    public static function message(string $code, array $params = []): string
    {
        return __('store_import.rows.'.$code, $params);
    }

    /** @return array{0: list<RowOutcome>, 1: list<RowOutcome>} */
    private function run(StoreImport $import): array
    {
        $context = new ImportContext($import->uploader()->value('employee_id'));
        $rows = $import->rows()->orderBy('sheet')->orderBy('row')->get();
        $items = [];
        $handovers = [];

        foreach ($rows as $row) {
            if ($row->sheet === StoreImportSheet::Items->value) {
                $items[] = new RowOutcome($row);
            } else {
                $handovers[] = new RowOutcome($row);
            }
        }

        foreach ($items as $outcome) {
            $this->item($outcome, $context, $import->update_details);
        }

        $this->duplicateItems($items);
        $newItems = $this->newItemsByName($items);

        foreach ($handovers as $outcome) {
            $this->handover($outcome, $context, $items, $newItems);
        }

        $this->duplicateHandovers($handovers);
        $this->stock($context, $items, $handovers);
        $this->save($import, $items, $handovers);

        return [$items, $handovers];
    }

    // ---- Items sheet (D1, D9) -------------------------------------------------------------------------------------

    private function item(RowOutcome $o, ImportContext $context, bool $updateDetails): void
    {
        $data = $o->row->data;

        if (($o->row->choice['skip'] ?? false) === true) {
            $o->skip('skipped_by_choice');

            return;
        }

        $this->formulas($o);
        $name = ImportText::clean($data['name'] ?? null);

        if ($name === '') {
            $o->error('missing_name');

            return;
        }

        $quantity = ImportText::decimal($data['quantity'] ?? null);
        $matches = $context->items($name);

        if (count($matches) > 1) {
            $o->error('ambiguous_item', ['name' => $name]);

            return;
        }

        if ($matches !== []) {
            $o->existing = $matches[0];

            if (! $updateDetails) {
                // D1: a re-import never changes stock or details unless "update details" was chosen.
                $o->skip($quantity !== null && $quantity !== false && Decimal::cmp($quantity, '0') > 0 ? 'existing_item_quantity' : 'existing_item');

                return;
            }

            $this->existingDetails($o, $context);

            return;
        }

        $this->newItem($o, $context, $name, $quantity);
    }

    /** D1 "update details": descriptive fields only; unit / kind / serial tracking stay once they define stock. */
    private function existingDetails(RowOutcome $o, ImportContext $context): void
    {
        $item = $o->existing;

        if ($item === null) {
            return;
        }

        $data = $o->row->data;
        $quantity = ImportText::decimal($data['quantity'] ?? null);

        if ($quantity !== null && $quantity !== false && Decimal::cmp($quantity, '0') > 0) {
            $o->warning('existing_quantity_ignored');
        }

        $category = ImportText::clean($data['category'] ?? null);

        if ($category !== '') {
            $known = $context->category($category);

            if ($known === null) {
                $this->newCategory($o, $category);
            } elseif ($known->id !== $item->category_id) {
                $o->categoryName = $known->name_ar;
            }
        }

        $locked = (bool) $item->getAttribute('movements_exists');
        $unit = $this->unit($o);

        if ($unit !== null && $unit !== $item->unit) {
            $locked ? $o->warning('detail_locked', ['field' => __('store_import.fields.unit')]) : $o->unit = $unit;
        }

        $kind = $this->kind($o);

        if ($kind !== null && $kind !== $item->kind) {
            $locked ? $o->warning('detail_locked', ['field' => __('store_import.fields.kind')]) : $o->kind = $kind;
        }

        $track = $this->trackSerials($o);

        if ($track !== null && $track !== $item->track_serials) {
            $locked || (int) $item->getAttribute('units_count') > 0
                ? $o->warning('detail_locked', ['field' => __('store_import.fields.track_serials')])
                : $o->trackSerials = $track;
        }

        if (($o->trackSerials ?? $item->track_serials) && ($o->kind ?? $item->kind) !== StoreItemKind::Returnable) {
            $o->error('serials_returnable_only');
        }

        $min = $this->minStock($o, $o->unit ?? $item->unit);

        if ($min !== null && Decimal::cmp($min, $item->min_stock) !== 0) {
            $o->minStock = $min;
        }

        $notes = $this->safeText($o, 'notes');

        if ($notes !== null && $notes !== $item->description) {
            $o->notes = $notes;
        }

        if (! $o->hasErrors() && $o->categoryName === null && $o->unit === null && $o->kind === null && $o->trackSerials === null && $o->minStock === null && $o->notes === null) {
            $o->skip('no_changes');
        }
    }

    private function newItem(RowOutcome $o, ImportContext $context, string $name, string|false|null $quantity): void
    {
        if (ImportText::isUnsafe($name)) {
            $o->error('unsafe_text', ['field' => __('store_import.fields.name')]);
        }

        $category = ImportText::clean($o->row->data['category'] ?? null);
        $category = $category === '' ? self::DEFAULT_CATEGORY : $category;
        $known = $context->category($category);

        if ($known === null) {
            $this->newCategory($o, $category);
        } else {
            $o->categoryName = $known->name_ar;
        }

        $o->unit = $this->unit($o) ?? StoreUnit::Piece;
        $o->kind = $this->kind($o) ?? StoreItemKind::Returnable;
        $o->trackSerials = $this->trackSerials($o) ?? false;
        $o->minStock = $this->minStock($o, $o->unit);
        $o->notes = $this->safeText($o, 'notes');

        if ($quantity === false) {
            $o->error('quantity_invalid', ['field' => __('store_import.fields.quantity')]);
        } elseif ($quantity !== null && ! $o->unit->allowsFractions() && ! ImportText::isWhole($quantity)) {
            $o->error('quantity_whole', ['unit' => __('store.units.'.$o->unit->value)]);
        } else {
            $o->openingQuantity = $quantity ?? '0.000';
        }

        if ($o->trackSerials && $o->kind !== StoreItemKind::Returnable) {
            $o->error('serials_returnable_only');
        }

        if ($o->trackSerials && $o->openingQuantity !== null && Decimal::cmp($o->openingQuantity, '0') > 0) {
            $o->error('serials_need_screen'); // serial numbers are recorded on screen, unit by unit
        }

        $opened = ImportText::date($o->row->data['opened_on'] ?? null);

        if ($opened === false) {
            $o->error('date_invalid', ['field' => __('store_import.fields.opened_on')]);
        } elseif ($opened !== null && $opened->greaterThan($context->today)) {
            $o->error('future_date', ['field' => __('store_import.fields.opened_on')]);
        } else {
            $o->openingOn = $opened;
        }
    }

    private function newCategory(RowOutcome $o, string $category): void
    {
        if (ImportText::isUnsafe($category)) {
            $o->error('unsafe_text', ['field' => __('store_import.fields.category')]);

            return;
        }

        $o->categoryName = $category;
        $o->info('new_category', ['category' => $category]);
    }

    /** @param  list<RowOutcome>  $items */
    private function duplicateItems(array $items): void
    {
        $groups = [];

        foreach ($items as $o) {
            if (! $o->skipped) {
                $groups[ImportText::key($o->row->data['name'] ?? null)][] = $o;
            }
        }

        foreach ($groups as $key => $group) {
            if ($key === '' || count($group) < 2) {
                continue;
            }

            $numbers = implode(', ', array_map(fn (RowOutcome $o): int => $o->row->row, $group));

            foreach ($group as $o) {
                $o->choice('duplicate_row', ['rows' => $numbers]);
            }
        }
    }

    /**
     * @param  list<RowOutcome>  $items
     * @return array<string, RowOutcome> new items of this file by exact name
     */
    private function newItemsByName(array $items): array
    {
        $new = [];

        foreach ($items as $o) {
            if (! $o->skipped && $o->existing === null) {
                $new[ImportText::key($o->row->data['name'] ?? null)] = $o;
            }
        }

        return $new;
    }

    // ---- Handovers sheet (D2, D5, D6, D7) ----------------------------------------------------------------------------

    /**
     * @param  list<RowOutcome>  $items
     * @param  array<string, RowOutcome>  $newItems
     */
    private function handover(RowOutcome $o, ImportContext $context, array $items, array $newItems): void
    {
        $data = $o->row->data;
        $choice = $o->row->choice ?? [];

        if (($choice['skip'] ?? false) === true) {
            $o->skip('skipped_by_choice');

            return;
        }

        if (ImportText::clean($data['handover_number'] ?? null) !== '') {
            $o->skip('numbered_handover', ['number' => ImportText::clean($data['handover_number'])]); // D2

            return;
        }

        $this->formulas($o);
        [$unit, $kind, $tracked, $opened] = $this->handoverItem($o, $context, $items, $newItems);

        $quantity = ImportText::decimal($data['quantity'] ?? null);

        if ($quantity === null || $quantity === false || Decimal::cmp($quantity, '0') <= 0) {
            $o->error('quantity_invalid', ['field' => __('store_import.fields.quantity')]);
        } elseif ($unit !== null && ! $unit->allowsFractions() && ! ImportText::isWhole($quantity)) {
            $o->error('quantity_whole', ['unit' => __('store.units.'.$unit->value)]);
        } else {
            $o->quantity = $quantity;
        }

        if ($tracked) {
            $o->error('serial_tracked'); // D5: serial units are handed over on screen
        }

        if ($kind === StoreItemKind::Consumable) {
            $o->info('consumable_no_custody');
        }

        $date = ImportText::date($data['date'] ?? null);

        if ($date === null) {
            $o->error('date_missing');
        } elseif ($date === false) {
            $o->error('date_invalid', ['field' => __('store_import.fields.date')]);
        } elseif ($date->greaterThan($context->today)) {
            $o->error('future_date', ['field' => __('store_import.fields.date')]);
        } elseif ($opened !== null && $date->lessThan($opened)) {
            $o->error('before_opening', ['date' => $opened->toDateString()]);
        } else {
            $o->date = $date;
        }

        $o->notes = $this->safeText($o, 'notes');
        $this->recipient($o, $context);
    }

    /**
     * Resolves the item (an existing one, or a new one of the items sheet).
     *
     * @param  list<RowOutcome>  $items
     * @param  array<string, RowOutcome>  $newItems
     * @return array{0: StoreUnit|null, 1: StoreItemKind|null, 2: bool, 3: CarbonImmutable|null} unit, kind, serial-tracked, opening date
     */
    private function handoverItem(RowOutcome $o, ImportContext $context, array $items, array $newItems): array
    {
        $name = ImportText::clean($o->row->data['name'] ?? null);

        if ($name === '') {
            $o->error('missing_name');

            return [null, null, false, null];
        }

        $new = $newItems[ImportText::key($name)] ?? null;

        if ($new !== null) {
            if ($new->status()->blocks()) {
                $o->error('item_row_invalid', ['row' => $new->row->row]);

                return [null, null, false, null];
            }

            $o->itemRow = $new->row->row;

            // A new item's opening balance counts before its handovers; only an explicit entry date bounds them.
            return [$new->unit, $new->kind, (bool) $new->trackSerials, $new->openingOn];
        }

        $matches = $context->items($name);

        if (count($matches) !== 1) {
            $o->error(count($matches) > 1 ? 'ambiguous_item' : 'unknown_item', ['name' => $name]);

            return [null, null, false, null];
        }

        $item = $matches[0];
        $o->itemId = $item->id;

        // An existing item updated by this file keeps its stock rules: the stored unit / kind / tracking apply.
        foreach ($items as $row) {
            if ($row->existing?->id === $item->id && ! $row->skipped && ! $row->status()->blocks()) {
                return [$row->unit ?? $item->unit, $row->kind ?? $item->kind, $row->trackSerials ?? $item->track_serials, $context->openedOn($item)];
            }
        }

        return [$item->unit, $item->kind, $item->track_serials, $context->openedOn($item)];
    }

    /** D7: employee number, exact name, folded suggestion, department; then the uploader's choice. */
    private function recipient(RowOutcome $o, ImportContext $context): void
    {
        $data = $o->row->data;
        $choice = $o->row->choice ?? [];
        $name = ImportText::clean($data['recipient'] ?? null);
        $departmentText = ImportText::clean($data['department'] ?? null);
        $departments = $departmentText === '' ? [] : $context->departmentsByName($departmentText);
        $employeeId = null;
        $departmentId = null;

        if (is_string($choice['employee_id'] ?? null)) {
            $employeeId = $context->employee($choice['employee_id'])?->id;

            if ($employeeId === null) {
                $o->error('invalid_choice');

                return;
            }
        } elseif (is_string($choice['department_id'] ?? null)) {
            $departmentId = $context->department($choice['department_id'])?->id;

            if ($departmentId === null) {
                $o->error('invalid_choice');

                return;
            }
        } elseif ($name !== '' || ImportText::clean($data['employee_number'] ?? null) !== '') {
            $employeeId = $this->matchEmployee($o, $context, $name, ($choice['accept_suggestion'] ?? false) === true);

            if ($employeeId === null) {
                return; // a choice is needed (the candidates are set)
            }
        } elseif ($departmentText !== '') {
            if (count($departments) !== 1) {
                $o->choice('unknown_department', ['department' => $departmentText]);

                return;
            }

            $departmentId = $departments[0];
        } else {
            $o->choice('no_recipient');

            return;
        }

        if ($employeeId !== null) {
            $employee = $context->employee($employeeId);

            if ($employee === null) {
                return;
            }

            if ($context->isTerminated($employee)) {
                $o->warning('terminated_employee', ['name' => $employee->full_name_ar]);
            }

            if ($departmentText !== '' && ! in_array($employee->department_id, $departments, true)) {
                $o->warning('department_mismatch', ['department' => $departmentText]);
            }

            $o->recipientType = RecipientType::Employee;
            $o->recipientId = $employee->id;
            $o->receivedBy = $employee->id;
        } elseif ($departmentId !== null) {
            $department = $context->department($departmentId);
            $receiver = $department === null ? null : $context->departmentReceiver($department);

            if ($receiver === null) {
                $o->error('department_without_receiver', ['department' => $department->name_ar ?? $departmentText]);

                return;
            }

            $o->recipientType = RecipientType::Department;
            $o->recipientId = $departmentId;
            $o->receivedBy = $receiver;
        }

        // G-11 / H-04: nobody records a handover to themselves (as recipient or as the department's receiver).
        if ($context->importerEmployeeId !== null && in_array($context->importerEmployeeId, [$o->receivedBy, $o->recipientType === RecipientType::Employee ? $o->recipientId : null], true)) {
            $o->error('self_handover');
        }
    }

    private function matchEmployee(RowOutcome $o, ImportContext $context, string $name, bool $acceptSuggestion): ?string
    {
        $number = ImportText::clean($o->row->data['employee_number'] ?? null);

        if ($number !== '') {
            $byNumber = $context->employeesByNumber($number);

            if (count($byNumber) === 1) {
                return $byNumber[0];
            }

            if ($name === '') {
                $o->choice('no_match', ['name' => $number]);
                $o->candidates = [];

                return null;
            }
        }

        $exact = $context->employeesByName($name);

        if (count($exact) === 1) {
            return $exact[0];
        }

        if (count($exact) > 1) {
            $o->choice('ambiguous_name', ['name' => $name]);
            $o->candidates = $context->candidates($exact);

            return null;
        }

        $folded = $context->employeesByFoldedName($name);

        if (count($folded) === 1 && $acceptSuggestion) {
            return $folded[0]; // the uploader confirmed the suggestion
        }

        $o->choice($folded === [] ? 'no_match' : 'folded_suggestion', ['name' => $name]);
        $o->candidates = $context->candidates($folded);

        return null;
    }

    /** @param  list<RowOutcome>  $handovers */
    private function duplicateHandovers(array $handovers): void
    {
        $groups = [];

        foreach ($handovers as $o) {
            if (! $o->skipped) {
                $d = $o->row->data;
                $key = implode('|', array_map(fn (string $f): string => ImportText::key($d[$f] ?? null), ['name', 'quantity', 'recipient', 'department', 'date', 'employee_number']));
                $groups[$key][] = $o;
            }
        }

        foreach ($groups as $group) {
            if (count($group) > 1) {
                $numbers = implode(', ', array_map(fn (RowOutcome $o): int => $o->row->row, $group));

                foreach ($group as $o) {
                    $o->warning('duplicate_row', ['rows' => $numbers]);
                }
            }
        }
    }

    // ---- Stock over time (D6) ------------------------------------------------------------------------------------

    /**
     * Applies the handovers oldest first against the current stock (existing items) or the opening balance (new items);
     * a row taking an item below zero is an error and takes nothing.
     *
     * @param  list<RowOutcome>  $items
     * @param  list<RowOutcome>  $handovers
     */
    private function stock(ImportContext $context, array $items, array $handovers): void
    {
        $balances = [];
        $earliest = [];

        foreach ($items as $o) {
            if ($o->existing === null && ! $o->skipped) {
                $balances['row:'.$o->row->row] = $o->openingQuantity ?? '0';
            }
        }

        foreach ($this->byDate($handovers) as $o) {
            if ($o->skipped || $o->hasErrors() || $o->quantity === null || $o->date === null) {
                continue;
            }

            $key = $o->itemId ?? ($o->itemRow !== null ? 'row:'.$o->itemRow : null);

            if ($key === null) {
                continue;
            }

            if (! array_key_exists($key, $balances)) {
                $balances[$key] = $o->itemId !== null ? ($context->item($o->itemId)->current_stock ?? '0') : '0';
            }

            $after = Decimal::sub($balances[$key], $o->quantity);

            if (Decimal::cmp($after, '0') < 0) {
                $o->error('below_zero', ['available' => Decimal::display($balances[$key])]);

                continue;
            }

            $balances[$key] = $after;

            if ($o->itemRow !== null) {
                $earliest[$o->itemRow] ??= $o->date;
            }
        }

        // A new item without an entry date opens on (before) its earliest handover in the file, else today.
        foreach ($items as $o) {
            if ($o->existing === null && ! $o->skipped && $o->openingOn === null) {
                $o->openingOn = $earliest[$o->row->row] ?? CarbonImmutable::now()->startOfDay();
            }
        }
    }

    /**
     * @param  list<RowOutcome>  $handovers
     * @return list<RowOutcome> oldest first, then by row
     */
    private function byDate(array $handovers): array
    {
        $sorted = $handovers;
        usort($sorted, fn (RowOutcome $a, RowOutcome $b): int => [$a->date?->toDateString() ?? '9999-12-31', $a->row->row] <=> [$b->date?->toDateString() ?? '9999-12-31', $b->row->row]);

        return $sorted;
    }

    // ---- Values --------------------------------------------------------------------------------------------------

    private function formulas(RowOutcome $o): void
    {
        $fields = $o->row->data['_formula'] ?? [];

        foreach (is_array($fields) ? $fields : [] as $field) {
            $o->error('formula_without_value', ['field' => __('store_import.fields.'.(is_string($field) ? $field : 'value'))]);
        }
    }

    private function unit(RowOutcome $o): ?StoreUnit
    {
        $unit = ImportText::unit($o->row->data['unit'] ?? null);

        if ($unit === false) {
            $o->error('unknown_unit', ['unit' => ImportText::clean($o->row->data['unit'] ?? null)]);

            return null;
        }

        return $unit;
    }

    private function kind(RowOutcome $o): ?StoreItemKind
    {
        $kind = ImportText::kind($o->row->data['kind'] ?? null);

        if ($kind === false) {
            $o->error('unknown_kind', ['kind' => ImportText::clean($o->row->data['kind'] ?? null)]);

            return null;
        }

        return $kind;
    }

    private function trackSerials(RowOutcome $o): ?bool
    {
        $value = ImportText::yesNo($o->row->data['track_serials'] ?? null);

        if ($value === 'invalid') {
            $o->error('invalid_yes_no', ['field' => __('store_import.fields.track_serials')]);

            return null;
        }

        return is_bool($value) ? $value : null;
    }

    private function minStock(RowOutcome $o, StoreUnit $unit): ?string
    {
        $min = ImportText::decimal($o->row->data['min_stock'] ?? null);

        if ($min === false || ($min !== null && ! $unit->allowsFractions() && ! ImportText::isWhole($min))) {
            $o->error('quantity_invalid', ['field' => __('store_import.fields.min_stock')]);

            return null;
        }

        return $min;
    }

    /** A free-text field, refused when it would start a formula (nothing stored starts with = + - @ TAB CR). */
    private function safeText(RowOutcome $o, string $field): ?string
    {
        $text = ImportText::clean($o->row->data[$field] ?? null);

        if ($text === '') {
            return null;
        }

        if (ImportText::isUnsafe($text)) {
            $o->error('unsafe_text', ['field' => __('store_import.fields.'.$field)]);

            return null;
        }

        return mb_substr($text, 0, 2000);
    }

    // ---- Persist -------------------------------------------------------------------------------------------------

    /**
     * @param  list<RowOutcome>  $items
     * @param  list<RowOutcome>  $handovers
     */
    private function save(StoreImport $import, array $items, array $handovers): void
    {
        $summary = [];

        foreach ([StoreImportSheet::Items->value => $items, StoreImportSheet::Handovers->value => $handovers] as $sheet => $outcomes) {
            if ($outcomes === []) {
                continue;
            }

            $counts = ['total' => 0] + array_fill_keys(array_map(fn (StoreImportRowStatus $s): string => $s->value, StoreImportRowStatus::cases()), 0);

            foreach ($outcomes as $o) {
                $counts['total']++;
                $counts[$o->status()->value]++;
                $this->saveRow($o->row, $o);
            }

            $summary[$sheet] = $counts;
        }

        $import->forceFill(['summary' => $summary])->save();
    }

    private function saveRow(StoreImportRow $row, RowOutcome $o): void
    {
        $row->forceFill([
            'status' => $o->status(),
            'messages' => $o->storedMessages(),
            'candidates' => $o->candidates,
        ]);

        if ($row->isDirty()) {
            $row->save();
        }
    }
}
