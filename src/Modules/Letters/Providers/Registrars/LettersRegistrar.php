<?php

declare(strict_types=1);

namespace Modules\Letters\Providers\Registrars;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Event;
use Modules\Identity\Events\ProtectedRolesChanged;
use Modules\Letters\Console\CloseWarningResponseWindowsCommand;
use Modules\Letters\Contracts\LetterRenderer;
use Modules\Letters\Events\ThankYouLetterDrafted;
use Modules\Letters\Events\ThankYouLetterIssued;
use Modules\Letters\Events\WarningAwaitingProposal;
use Modules\Letters\Events\WarningDecided;
use Modules\Letters\Events\WarningDismissed;
use Modules\Letters\Events\WarningInformed;
use Modules\Letters\Events\WarningProposed;
use Modules\Letters\Events\WarningRecommended;
use Modules\Letters\Events\WarningRecorded;
use Modules\Letters\Events\WarningResponded;
use Modules\Letters\Listeners\NotifySeatBacklog;
use Modules\Letters\Listeners\SendLetterNotifications;
use Modules\Letters\Services\MpdfLetterRenderer;
use Modules\Shared\Providers\Registrars\Registrar;

/** Letters bindings, the warnings:response-deadlines command (schedule it daily) and the notification listeners. */
final class LettersRegistrar implements Registrar
{
    public function register(Application $app): void
    {
        $app->bind(LetterRenderer::class, MpdfLetterRenderer::class);
    }

    public function boot(Application $app): void
    {
        if ($app->runningInConsole()) {
            \Illuminate\Console\Application::starting(function ($artisan): void {
                $artisan->resolveCommands([CloseWarningResponseWindowsCommand::class]);
            });
        }

        Event::listen(ThankYouLetterIssued::class, [SendLetterNotifications::class, 'thankYouIssued']);
        Event::listen(ThankYouLetterDrafted::class, [SendLetterNotifications::class, 'thankYouAwaitingApproval']);
        Event::listen(ProtectedRolesChanged::class, NotifySeatBacklog::class);
        Event::listen(WarningRecommended::class, [SendLetterNotifications::class, 'recommended']);
        Event::listen(WarningRecorded::class, [SendLetterNotifications::class, 'recorded']);
        Event::listen(WarningResponded::class, [SendLetterNotifications::class, 'responded']);
        Event::listen(WarningAwaitingProposal::class, [SendLetterNotifications::class, 'awaitingProposal']);
        Event::listen(WarningProposed::class, [SendLetterNotifications::class, 'proposed']);
        Event::listen(WarningDecided::class, [SendLetterNotifications::class, 'decided']);
        Event::listen(WarningInformed::class, [SendLetterNotifications::class, 'informed']);
        Event::listen(WarningDismissed::class, [SendLetterNotifications::class, 'dismissed']);
    }
}
