<?php

declare(strict_types=1);

namespace Modules\HrImports\Contracts;

use Modules\HrImports\Models\HrImport;
use Modules\HrImports\Models\HrImportRow;
use Modules\Identity\Models\User;

/**
 * One kind of HR import (employees, opening balances, contracts). The framework (preview, choices, confirm) calls it;
 * it never writes the import rows itself.
 */
interface HrImportKindHandler
{
    /**
     * Validates every row against the CURRENT data, as the uploader would be checked by the single endpoint, and sets
     * each row's status / messages / conflict through RowCheck::finish() (not saved). Runs at preview, after choices,
     * and again under lock at confirm. Duplicates inside the file are errors on every row involved.
     *
     * @param  list<HrImportRow>  $rows  every row of the import, choices included
     */
    public function check(HrImport $import, array $rows, User $uploader): void;

    /**
     * Applies the rows that are `ok` (choices resolved) through the single endpoints' own actions, inside the confirm's
     * transaction: any exception rolls the whole import back.
     *
     * @param  list<HrImportRow>  $rows  the `ok` rows, in row order
     * @return list<array<string, string>> the new accounts' one-time details (employees only; else [])
     */
    public function apply(HrImport $import, array $rows, User $uploader): array;
}
