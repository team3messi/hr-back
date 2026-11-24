<?php

declare(strict_types=1);

namespace Modules\HrImports\Kinds;

use Modules\HrImports\Contracts\HrImportKindHandler;
use Modules\HrImports\Models\HrImport;
use Modules\HrImports\Services\RowCheck;
use Modules\Identity\Models\User;

/** Placeholder for a kind not built yet: every row is an error, so nothing can be applied. */
final class UnsupportedKind implements HrImportKindHandler
{
    public function check(HrImport $import, array $rows, User $uploader): void
    {
        foreach ($rows as $row) {
            $check = new RowCheck($row);
            $check->error('kind_unavailable');
            $check->finish();
        }
    }

    public function apply(HrImport $import, array $rows, User $uploader): array
    {
        return [];
    }
}
