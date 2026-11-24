<?php

declare(strict_types=1);

namespace Modules\HrImports\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\HrImports\Enums\HrImportChoice;
use Modules\HrImports\Models\HrImport;
use Modules\HrImports\Models\HrImportRow;
use Modules\HrImports\Services\HrImportAccess;

/**
 * PATCH hr-imports/{id}/choices: the uploader's answer per row (skip | update), then the preview is rebuilt. `skip`
 * fits any row; `update` only a row whose conflict can be settled by updating the existing record (an existing
 * employee number). An unknown row or an update that does not fit → 422 (choices.N.*), nothing saved.
 */
final readonly class SaveHrImportChoices
{
    public function __construct(private BuildHrImportPreview $preview, private HrImportAccess $access) {}

    /** @param  list<array{row: int, action: HrImportChoice}>  $choices */
    public function handle(HrImport $import, array $choices): HrImport
    {
        return DB::transaction(function () use ($import, $choices): HrImport {
            $locked = HrImport::query()->whereKey($import->id)->lockForUpdate()->firstOrFail();
            $this->access->open($locked);

            $rows = $locked->rows()->get()->keyBy('row');

            foreach ($choices as $index => $choice) {
                $row = $rows->get($choice['row']);

                if (! $row instanceof HrImportRow) {
                    throw ValidationException::withMessages(["choices.{$index}.row" => __('hr_import.choice_unknown_row')]);
                }

                if ($choice['action'] === HrImportChoice::Update && ($row->conflict['updatable'] ?? false) !== true) {
                    throw ValidationException::withMessages(["choices.{$index}.action" => __('hr_import.choice_update_not_allowed')]);
                }

                $row->forceFill(['choice' => $choice['action']])->save();
            }

            $this->preview->revalidate($locked);

            return $locked;
        });
    }
}
