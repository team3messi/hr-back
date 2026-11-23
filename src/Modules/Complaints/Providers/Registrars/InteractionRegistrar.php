<?php

declare(strict_types=1);

namespace Modules\Complaints\Providers\Registrars;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\Complaints\Actions\RerouteComplaintsOnManagerChange;
use Modules\Complaints\Events\ComplaintClosed;
use Modules\Complaints\Events\ComplaintDisclosed;
use Modules\Complaints\Events\ComplaintFiled;
use Modules\Complaints\Events\ComplaintMessagePosted;
use Modules\Complaints\Events\ComplaintOverdue;
use Modules\Complaints\Events\ComplaintRouted;
use Modules\Complaints\Listeners\ClearDirectorOnHrRemoval;
use Modules\Complaints\Listeners\NotifyFilledExecutiveSeat;
use Modules\Complaints\Listeners\SendComplaintNotifications;
use Modules\Identity\Events\ProtectedRolesChanged;
use Modules\Organization\Models\Department;
use Modules\Shared\Providers\Registrars\Registrar;

/** Complaint interaction (messages, attachments, access log, stats, notifications): event listeners. */
final class InteractionRegistrar implements Registrar
{
    public function register(Application $app): void {}

    public function boot(Application $app): void
    {
        Event::listen(ComplaintMessagePosted::class, [SendComplaintNotifications::class, 'messagePosted']);
        Event::listen(ComplaintFiled::class, [SendComplaintNotifications::class, 'filed']);
        Event::listen(ComplaintRouted::class, [SendComplaintNotifications::class, 'routed']);
        Event::listen(ComplaintClosed::class, [SendComplaintNotifications::class, 'closed']);
        Event::listen(ComplaintDisclosed::class, [SendComplaintNotifications::class, 'disclosed']);
        Event::listen(ComplaintOverdue::class, [SendComplaintNotifications::class, 'overdue']);
        // V20: a filled CEO / Deputy CEO seat picks up the complaints that waited for it.
        Event::listen(ProtectedRolesChanged::class, NotifyFilledExecutiveSeat::class);
        // G-02 / H-14: losing hr clears the HR director setting.
        Event::listen(ProtectedRolesChanged::class, ClearDirectorOnHrRemoval::class);
        // G-07 / G-40: a new department manager never inherits its complaints: they move to HR (after commit).
        Department::updated(function (Department $department): void {
            if ($department->wasChanged('manager_employee_id')) {
                DB::afterCommit(fn () => app(RerouteComplaintsOnManagerChange::class)->handle($department));
            }
        });
    }
}
