<?php

declare(strict_types=1);

namespace Modules\Circulars\Actions;

use Modules\Circulars\Models\Circular;
use Modules\Circulars\Models\CircularRecipient;
use Modules\Identity\Models\User;

/** Shows a circular; when the viewer is a recipient, records the first read. */
final class ShowCircular
{
    public function handle(Circular $circular, User $viewer): Circular
    {
        if ($viewer->employee_id !== null) {
            CircularRecipient::query()
                ->where('circular_id', $circular->id)
                ->where('employee_id', $viewer->employee_id)
                ->whereNull('read_at')
                ->update(['read_at' => now(), 'updated_at' => now()]);
        }

        return $circular->load(['author.employee', 'department', 'attachments', 'recipients' => fn ($r) => $r->where('employee_id', $viewer->employee_id)]);
    }
}
