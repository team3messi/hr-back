<?php

declare(strict_types=1);

namespace Modules\Workflow\Http\Requests\Concerns;

use Illuminate\Support\Facades\Gate;
use Modules\Workflow\Models\ApprovalInstanceStep;

/**
 * A.18 / RA-2: deciding a step. The step's decider (or their delegate) goes on; anyone else gets 404 unless they may
 * see the request itself (then 403), so a step never confirms that a hidden request exists.
 */
trait AuthorizesStepDecision
{
    public function authorize(): bool
    {
        $step = $this->route('approvalStep');

        if (! $step instanceof ApprovalInstanceStep) {
            return false;
        }

        if (Gate::allows('decide', $step)) {
            return true;
        }

        abort_unless(Gate::allows('view', $step->instance->subject), 404);

        return false;
    }
}
