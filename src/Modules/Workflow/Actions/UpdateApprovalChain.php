<?php

declare(strict_types=1);

namespace Modules\Workflow\Actions;

use Modules\Workflow\Models\ApprovalChain;

/** Renames or (de)activates a chain (D1, audited). Without an active chain, requests of its type can't be submitted. */
final class UpdateApprovalChain
{
    /** @param  array{name_ar?: string, name_en?: string|null, is_active?: bool}  $changes */
    public function handle(ApprovalChain $chain, array $changes): ApprovalChain
    {
        $chain->fill($changes)->save();

        return $chain->load('steps');
    }
}
