<?php

declare(strict_types=1);

namespace Modules\Recruitment\Providers\Registrars;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Event;
use Modules\Recruitment\Console\PurgeCandidatesCommand;
use Modules\Recruitment\Events\CandidateForDepartment;
use Modules\Recruitment\Events\InterviewNotesAdded;
use Modules\Recruitment\Events\InterviewScheduled;
use Modules\Recruitment\Listeners\SendRecruitmentNotifications;
use Modules\Shared\Providers\Registrars\Registrar;

/** Recruitment (worker 4): the recruitment:purge command (scheduled daily by the lead) and the R9 notifications. */
final class RecruitmentRegistrar implements Registrar
{
    public function register(Application $app): void {}

    public function boot(Application $app): void
    {
        if ($app->runningInConsole()) {
            \Illuminate\Console\Application::starting(function ($artisan): void {
                $artisan->resolveCommands([PurgeCandidatesCommand::class]);
            });
        }

        Event::listen(CandidateForDepartment::class, [SendRecruitmentNotifications::class, 'newCandidate']);
        Event::listen(InterviewScheduled::class, [SendRecruitmentNotifications::class, 'interviewScheduled']);
        Event::listen(InterviewNotesAdded::class, [SendRecruitmentNotifications::class, 'notesAdded']);
    }
}
