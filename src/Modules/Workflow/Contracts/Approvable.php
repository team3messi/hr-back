<?php

declare(strict_types=1);

namespace Modules\Workflow\Contracts;

use Modules\Employees\Models\Employee;
use Modules\Workflow\Enums\RequestType;

/**
 * Implemented by every model that goes through an approval chain (leave request, administrative need, ...).
 * The engine knows nothing about leave: it calls these hooks inside the decision's database transaction.
 *
 * $instance is the Workflow module's ApprovalInstance model (typed loosely here so this contract has no
 * dependency on a model that is built in parallel).
 */
interface Approvable
{
    public function requesterEmployee(): Employee;

    public function requestType(): RequestType;

    public function onFinalApproval(object $instance): void;

    public function onRejected(object $instance): void;

    public function onCancelled(object $instance): void;
}
