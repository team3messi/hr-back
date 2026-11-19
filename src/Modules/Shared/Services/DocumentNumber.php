<?php

declare(strict_types=1);

namespace Modules\Shared\Services;

use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Gap-free yearly numbering (document_counters, row locked FOR UPDATE inside the caller's transaction):
 * next('handover', 'HO') → HO-2026-0001, HO-2026-0002...
 */
final class DocumentNumber
{
    public function next(string $kind, string $prefix): string
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('DocumentNumber must run inside a database transaction.');
        }

        $year = now()->format('Y');
        $key = "{$kind}:{$year}";

        DB::table('document_counters')->insertOrIgnore(['key' => $key, 'last_number' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $row = DB::table('document_counters')->where('key', $key)->lockForUpdate()->first(['last_number']);
        $number = (is_object($row) && is_numeric($row->last_number) ? (int) $row->last_number : 0) + 1;
        DB::table('document_counters')->where('key', $key)->update(['last_number' => $number, 'updated_at' => now()]);

        return sprintf('%s-%s-%04d', $prefix, $year, $number);
    }
}
