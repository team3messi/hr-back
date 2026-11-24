<?php

declare(strict_types=1);

namespace Modules\HrImports\Actions;

use Illuminate\Support\Facades\DB;
use Modules\HrImports\Enums\HrImportRowStatus;
use Modules\HrImports\Enums\HrImportStatus;
use Modules\HrImports\Models\HrImport;
use Modules\HrImports\Models\HrImportRow;
use Modules\Identity\Models\User;

/**
 * Runs the kind's validation over every row (with the uploader's choices) and stores each row's status, messages and
 * conflict, plus the per-status counts. The first build opens the 30-minute preview window; a rebuild after choices
 * keeps it.
 */
final readonly class BuildHrImportPreview
{
    public function handle(HrImport $import, bool $first = false): HrImport
    {
        return DB::transaction(function () use ($import, $first): HrImport {
            $locked = HrImport::query()->whereKey($import->id)->lockForUpdate()->firstOrFail();
            $this->revalidate($locked);

            if ($first) {
                $locked->forceFill([
                    'status' => HrImportStatus::PreviewReady,
                    'preview_ready_at' => now(),
                    'expires_at' => now()->addMinutes(HrImport::PREVIEW_MINUTES),
                ])->save();
            }

            return $locked;
        });
    }

    /**
     * Validates and saves every row; returns them (in row order).
     *
     * @return list<HrImportRow>
     */
    public function revalidate(HrImport $import): array
    {
        /** @var list<HrImportRow> $rows */
        $rows = array_values($import->rows()->get()->all());
        $uploader = User::query()->findOrFail($import->uploaded_by_user_id);

        app($import->kind->handler())->check($import, $rows, $uploader);

        $counts = array_fill_keys(array_map(fn (HrImportRowStatus $s): string => $s->value, HrImportRowStatus::cases()), 0);

        foreach ($rows as $row) {
            $row->save();
            $counts[$row->status->value]++;
        }

        $import->forceFill(['summary' => ['rows_total' => count($rows), ...$counts]])->save();

        return $rows;
    }
}
