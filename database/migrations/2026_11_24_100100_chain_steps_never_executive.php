<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * V29 (review finding L-V29a): chain steps saved with the ceo or deputy_ceo role before V29 become hr steps, so no
 * stored chain can route an approval to the CEO or the Deputy. The chain editor refuses those roles from now on.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('approval_chain_steps')
            ->where('approver_kind', 'role')
            ->whereIn('approver_role', ['ceo', 'deputy_ceo'])
            ->update(['approver_role' => 'hr', 'updated_at' => now()]);
    }

    public function down(): void
    {
        // Not reversible: the original executive roles are not kept (they must never come back).
    }
};
