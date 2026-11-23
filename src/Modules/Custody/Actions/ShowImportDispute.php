<?php

declare(strict_types=1);

namespace Modules\Custody\Actions;

use Modules\Custody\Models\CustodyImportDispute;
use Modules\Custody\Services\ImportDisputeAccess;
use Modules\Identity\Models\User;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** One dispute, for those who may see it (404 otherwise, M-1). */
final readonly class ShowImportDispute
{
    public const array RELATIONS = ['submittedBy.employee', 'decidedBy.employee', 'employee', 'department', 'lines.record.item'];

    public function __construct(private ImportDisputeAccess $access) {}

    public function handle(User $viewer, CustodyImportDispute $dispute): CustodyImportDispute
    {
        if (! $this->access->mayView($viewer, $dispute)) {
            throw new NotFoundHttpException;
        }

        return $dispute->load(self::RELATIONS);
    }
}
