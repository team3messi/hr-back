<?php

declare(strict_types=1);

namespace Modules\Complaints\Providers\Registrars;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\Complaints\Actions\MoveComplaintsToDeputyOnCeoSeat;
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
use Modules\Identity\Enums\Role;
use Modules\Identity\Events\ProtectedRolesChanged;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Shared\Providers\Registrars\Registrar;
use Spatie\Permission\Events\RoleAttachedEvent;
use Spatie\Permission\Models\Role as SpatieRole;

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
        // V30: an accused who takes the CEO seat: their open complaints move to the Deputy CEO alone. Spatie's role events
        // (permission.events_enabled) cover every path, including a direct assignRole.
        Event::listen(RoleAttachedEvent::class, function (RoleAttachedEvent $event): void {
            if ($event->model instanceof User && self::attachesCeo($event->rolesOrIds)) {
                app(MoveComplaintsToDeputyOnCeoSeat::class)->handle($event->model);
            }
        });
        // G-02 / H-14: losing hr clears the HR director setting.
        Event::listen(ProtectedRolesChanged::class, ClearDirectorOnHrRemoval::class);
        // G-07 / G-40: a new department manager never inherits its complaints: they move to HR (after commit).
        // L-V30a: when the new manager is the CEO, the complaints naming the department (now the CEO's office) then move
        // to the Deputy CEO alone, as on a seat change (every path that sets a manager saves the model).
        Department::updated(function (Department $department): void {
            if ($department->wasChanged('manager_employee_id')) {
                DB::afterCommit(function () use ($department): void {
                    app(RerouteComplaintsOnManagerChange::class)->handle($department);

                    $managerId = $department->manager_employee_id;
                    $manager = $managerId === null ? null : User::query()->where('employee_id', $managerId)->first();

                    if ($manager instanceof User && $manager->hasRole(Role::Ceo->value)) {
                        app(MoveComplaintsToDeputyOnCeoSeat::class)->handle($manager, 'ceo_became_manager');
                    }
                });
            }
        });
    }

    /** Whether the attached roles (ids, names or models, as spatie passes them) include the ceo role. */
    private static function attachesCeo(mixed $rolesOrIds): bool
    {
        $values = $rolesOrIds instanceof Collection ? $rolesOrIds->all() : (is_array($rolesOrIds) ? $rolesOrIds : [$rolesOrIds]);
        $ceoId = SpatieRole::query()->where('name', Role::Ceo->value)->value('id');

        foreach ($values as $value) {
            $matches = match (true) {
                $value instanceof SpatieRole => $value->name === Role::Ceo->value,
                is_int($value), is_string($value) => $value === Role::Ceo->value || (string) $value === (string) $ceoId,
                default => false,
            };

            if ($matches) {
                return true;
            }
        }

        return false;
    }
}
