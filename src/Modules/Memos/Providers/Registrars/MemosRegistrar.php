<?php

declare(strict_types=1);

namespace Modules\Memos\Providers\Registrars;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Modules\Employees\Events\EmployeeTerminated;
use Modules\Memos\Listeners\CancelMemosOnTermination;
use Modules\Memos\Models\Memo;
use Modules\Memos\Policies\MemoPolicy;
use Modules\Shared\Providers\Registrars\Registrar;

/** Reactions to other modules. */
final class MemosRegistrar implements Registrar
{
    public function register(Application $app): void {}

    public function boot(Application $app): void
    {
        Event::listen(EmployeeTerminated::class, [CancelMemosOnTermination::class, 'handle']);

        // A.18: what the memo / issue show endpoints check, for the `visible` middleware on their action routes and
        // for an approval step of a memo (`view` on the request decides 404 vs 403).
        Gate::policy(Memo::class, MemoPolicy::class);
        Gate::define(MemoPolicy::VIEW_ISSUE, [MemoPolicy::class, 'viewIssue']);
    }
}
