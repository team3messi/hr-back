<?php

declare(strict_types=1);

namespace Modules\Store\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Store\Models\StoreImportRow;
use Modules\Store\Services\Import\ImportText;
use Modules\Store\Services\Import\RoomWorkbookParser;
use Modules\Store\Services\Import\StoreImportValidator;

/** @mixin StoreImportRow */
final class StoreImportRowResource extends JsonResource
{
    /** The fields a row may carry (WorkbookParser::COLUMNS of both sheets). */
    private const array FIELDS = ['name', 'quantity', 'notes', 'opened_on', 'category', 'unit', 'kind', 'track_serials', 'min_stock',
        'recipient', 'department', 'date', 'employee_number', 'handover_number', 'room', 'responsible', 'condition', 'serial'];

    /** The message parameters used by store_import.rows.*. */
    private const array PARAMS = ['field', 'name', 'row', 'rows', 'unit', 'kind', 'date', 'available', 'department', 'category', 'number', 'room', 'responsible', 'condition'];

    /**
     * @return array{sheet: string, row_kind: 'room'|'line', row: int, status: 'ok'|'skipped'|'error'|'warning'|'needs_choice', values: array{name?: string, quantity?: string, notes?: string, opened_on?: string, category?: string, unit?: string, kind?: string, track_serials?: string, min_stock?: string, recipient?: string, department?: string, date?: string, employee_number?: string, handover_number?: string, room?: string, responsible?: string, condition?: string, serial?: string}, messages: list<array{code: string, message: string, params: array{field?: string, name?: string, row?: string, rows?: string, unit?: string, kind?: string, date?: string, available?: string, department?: string, category?: string, number?: string, room?: string, responsible?: string, condition?: string}}>, candidates?: list<array{id: string, employee_number: string, name: string}>, choice: array{employee_id?: string, department_id?: string, room_id?: string, accept_suggestion?: bool, skip?: bool}|null}
     */
    public function toArray(Request $request): array
    {
        /** @var StoreImportRow $row */
        $row = $this->resource;
        $values = [];

        foreach (self::FIELDS as $field) {
            $text = ImportText::clean($row->data[$field] ?? null);

            if ($text !== '') {
                $values[$field] = $text;
            }
        }

        $messages = [];

        foreach ($row->messages ?? [] as $m) {
            $params = [];

            foreach (self::PARAMS as $key) {
                if (array_key_exists($key, $m['params'])) {
                    $params[$key] = (string) $m['params'][$key];
                }
            }

            $messages[] = ['code' => $m['code'], 'message' => StoreImportValidator::message($m['code'], $m['params']), 'params' => $params];
        }

        $choice = null;

        if ($row->choice !== null) {
            $choice = [];

            foreach (['employee_id', 'department_id', 'room_id'] as $key) {
                if (is_string($row->choice[$key] ?? null)) {
                    $choice[$key] = $row->choice[$key];
                }
            }

            foreach (['accept_suggestion', 'skip'] as $key) {
                if (is_bool($row->choice[$key] ?? null)) {
                    $choice[$key] = $row->choice[$key];
                }
            }
        }

        $data = [
            /** Store workbook: items | handovers; room forms: the 1-based sheet index. */
            'sheet' => $row->sheet,
            /** Room forms: `room` = the sheet's room row (its room text, date, responsible), `line` = a table line. */
            'row_kind' => ($row->data['_kind'] ?? null) === RoomWorkbookParser::ROOM_KIND ? 'room' : 'line',
            'row' => $row->row,
            'status' => $row->status->value,
            /**
             * The cell values read from the file, as text (never a formula).
             *
             * @var array<string, string>
             */
            'values' => $values,
            /** Why the row has its status: code + params, and the message in the request language. */
            'messages' => $messages,
            /** The uploader's choice for this row, if any. */
            'choice' => $choice,
            /** Employees to choose from (SI-D7): {id, employee_number, name} only; absent when there is no choice to make. */
            'candidates' => $this->when($row->candidates !== null, $row->candidates),
        ];

        return $data;
    }
}
