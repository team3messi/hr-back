<?php

declare(strict_types=1);

namespace Modules\Store\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;
use Modules\Store\Enums\StoreImportSheet;
use Modules\Store\Models\StoreImport;
use Modules\Store\Models\StoreImportRow;
use Modules\Store\Services\Import\RoomImportValidator;
use Modules\Store\Services\Import\RoomWorkbookParser;
use Modules\Store\Services\Import\StoreImportAccess;
use Modules\Store\Services\Import\StoreImportValidator;

/**
 * PATCH store/imports/{id}/choices (§3 step 3): the uploader's choices for flagged rows. Store workbook: recipient
 * employee or department, accepting a letter-folded suggestion, skipping a row (items rows: skip only). Room forms
 * (R10): `{sheet, room_id}` (no row) picks the sheet's room; `{sheet, row, skip}` skips a line (on the room's own row:
 * the whole sheet). A choice replaces the row's earlier one; `skip: false` / `accept_suggestion: false` clear it. The
 * preview is re-validated at once; each save is audited.
 */
final class SaveStoreImportChoices
{
    public function __construct(
        private readonly StoreImportAccess $access,
        private readonly StoreImportValidator $validator,
        private readonly RoomImportValidator $roomValidator,
        private readonly AuditLogger $audit,
    ) {}

    /** @param  list<array{sheet: string, row: int|null, employee_id?: string, department_id?: string, room_id?: string, accept_suggestion?: bool, skip?: bool}>  $choices */
    public function handle(StoreImport $import, User $user, array $choices): StoreImport
    {
        return DB::transaction(function () use ($import, $user, $choices): StoreImport {
            $locked = StoreImport::query()->whereKey($import->id)->lockForUpdate()->firstOrFail();
            $this->access->open($locked);

            foreach ($choices as $index => $choice) {
                $row = $this->target($locked, $choice, $index);
                $value = $this->value($choice);
                $this->assertApplicable($locked, $row, $value, $index);
                $row->forceFill(['choice' => $value])->save();
            }

            $this->audit->record(AuditAction::StoreImportChoicesSaved, $locked, meta: [
                'store_import_id' => $locked->id,
                'choices' => $choices,
            ], actorUserId: $user->id);

            $locked->isRooms() ? $this->roomValidator->preview($locked) : $this->validator->preview($locked);

            return $locked;
        });
    }

    /** @param  array{sheet: string, row: int|null, room_id?: string}  $choice */
    private function target(StoreImport $import, array $choice, int $index): StoreImportRow
    {
        $query = $import->rows()->where('sheet', $choice['sheet']);

        // A room choice names the sheet only: it lands on the sheet's room row.
        $row = $import->isRooms() && $choice['row'] === null
            ? $query->get()->first(fn (StoreImportRow $r): bool => ($r->data['_kind'] ?? null) === RoomWorkbookParser::ROOM_KIND)
            : ($choice['row'] === null ? null : $query->where('row', $choice['row'])->first());

        if (! $row instanceof StoreImportRow) {
            throw ValidationException::withMessages(["choices.{$index}.row" => __('store_import.choices.unknown_row')]);
        }

        return $row;
    }

    /** @param  array<string, string|true>|null  $value */
    private function assertApplicable(StoreImport $import, StoreImportRow $row, ?array $value, int $index): void
    {
        if ($value === null || isset($value['skip'])) {
            return;
        }

        $isRoomRow = ($row->data['_kind'] ?? null) === RoomWorkbookParser::ROOM_KIND;
        $allowed = $import->isRooms()
            ? ($isRoomRow && isset($value['room_id']))
            : ($row->sheet === StoreImportSheet::Handovers->value && ! isset($value['room_id']));

        if (! $allowed) {
            throw ValidationException::withMessages(["choices.{$index}" => __('store_import.choices.not_applicable')]);
        }
    }

    /**
     * @param  array{sheet: string, row: int|null, employee_id?: string, department_id?: string, room_id?: string, accept_suggestion?: bool, skip?: bool}  $choice
     * @return array<string, string|true>|null null clears the row's choice
     */
    private function value(array $choice): ?array
    {
        return match (true) {
            isset($choice['employee_id']) => ['employee_id' => $choice['employee_id']],
            isset($choice['department_id']) => ['department_id' => $choice['department_id']],
            isset($choice['room_id']) => ['room_id' => $choice['room_id']],
            ($choice['skip'] ?? false) === true => ['skip' => true],
            ($choice['accept_suggestion'] ?? false) === true => ['accept_suggestion' => true],
            default => null,
        };
    }
}
