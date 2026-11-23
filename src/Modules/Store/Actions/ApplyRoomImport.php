<?php

declare(strict_types=1);

namespace Modules\Store\Actions;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Custody\Actions\RegisterRoomContents;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;
use Modules\Store\Enums\StoreImportStatus;
use Modules\Store\Models\StoreImport;
use Modules\Store\Services\Import\ImportRowError;
use Modules\Store\Services\Import\RoomImportValidator;

/**
 * The confirm of a rooms import (ROOMS_PLAN R10; called by ApplyStoreImport for template=rooms): re-validates every
 * sheet against the current database with the stored choices, then registers each room's lines as ONE registration
 * handover (R4-2: no stock movement) through RegisterRoomContents. All or nothing: any error, any choice still needed,
 * or a refusal by the registration → 422 and nothing written (the refreshed row statuses are kept).
 */
final readonly class ApplyRoomImport
{
    public function __construct(
        private RoomImportValidator $validator,
        private RegisterRoomContents $register,
        private AuditLogger $audit,
    ) {}

    /** @throws ValidationException errors keyed "<sheet>.<row>" (422, nothing applied) */
    public function handle(StoreImport $import, User $actor): StoreImport
    {
        /** @var list<ImportRowError> $errors */
        $errors = [];

        $applied = DB::transaction(function () use ($import, $actor, &$errors): ?StoreImport {
            $locked = StoreImport::query()->whereKey($import->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== StoreImportStatus::PreviewReady || $locked->applied_at !== null) {
                throw new HttpResponseException(response()->json(['message' => __('store_import.import_not_ready'), 'code' => 'import_not_ready'], 409));
            }

            $plan = $this->validator->plan($locked);

            if ($plan->errors !== []) {
                $errors = $plan->errors;

                return null; // commit the refreshed row statuses only
            }

            $handovers = [];
            $lines = 0;

            DB::transaction(function () use ($plan, $actor, &$handovers, &$lines): void {
                foreach ($plan->rooms as $room) {
                    try {
                        $handovers[] = $this->register->handle($room->room, $room->lines, $actor)->id;
                    } catch (ValidationException $e) {
                        // A refusal the preview could not foresee (e.g. the room's responsible changed): name the sheet.
                        throw ValidationException::withMessages(["{$room->sheet}.0" => array_values(array_merge(...array_values($e->errors())))]);
                    }

                    $lines += count($room->lines);
                }
            });

            $path = $locked->file_path;
            $locked->forceFill(['status' => StoreImportStatus::Applied, 'applied_at' => now(), 'file_path' => null])->save();
            $this->audit->record(AuditAction::StoreImportApplied, $locked, meta: [
                'store_import_id' => $locked->id,
                'template' => $locked->template->value,
                'rooms' => count($handovers),
                'lines' => $lines,
                'handover_ids' => $handovers,
            ], actorUserId: $actor->id);

            if ($path !== null) {
                DB::afterCommit(fn (): bool => Storage::disk('local')->delete($path));
            }

            return $locked;
        });

        if (! $applied instanceof StoreImport) {
            throw ValidationException::withMessages(ApplyStoreImport::messages($errors));
        }

        return $applied;
    }
}
