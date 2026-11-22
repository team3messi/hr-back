<?php

declare(strict_types=1);

namespace Modules\Complaints\Providers\Registrars;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Application as ConsoleApplication;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Complaints\Console\ProcessOverdueComplaintsCommand;
use Modules\Complaints\Console\ReencryptComplaintsCommand;
use Modules\Complaints\Contracts\ComplaintVisibility;
use Modules\Complaints\OpenApi\ComplaintOpenApi;
use Modules\Complaints\Services\ComplaintVisibilityService;
use Modules\Shared\Providers\Registrars\Registrar;

/** Core complaints feature (slave1): the visibility contract binding and the overdue command. */
final class CoreRegistrar implements Registrar
{
    public const string FILING_LIMITER = 'complaints-filing';

    public const string POSTING_LIMITER = 'complaints-posting';

    public function register(Application $app): void
    {
        $app->bind(ComplaintVisibility::class, ComplaintVisibilityService::class);
    }

    public function boot(Application $app): void
    {
        // Phase 10 A1: typed views + discriminator for the generated frontend client (docs only).
        ComplaintOpenApi::register();

        // P-C01: filing and posting notify handlers, so a flood is throttled per user (10 filings, 30 messages or
        // attachments an hour). The answer is a plain 429; nothing about the complaints is revealed.
        RateLimiter::for(self::FILING_LIMITER, fn (Request $request): Limit => Limit::perHour(10)
            ->by('complaints-filing:'.($request->user()?->getAuthIdentifier() ?? $request->ip()))
            ->response(fn (): JsonResponse => response()->json(['message' => __('complaints.too_many_requests')], 429)));
        RateLimiter::for(self::POSTING_LIMITER, fn (Request $request): Limit => Limit::perHour(30)
            ->by('complaints-posting:'.($request->user()?->getAuthIdentifier() ?? $request->ip()))
            ->response(fn (): JsonResponse => response()->json(['message' => __('complaints.too_many_requests')], 429)));

        if ($app->runningInConsole()) {
            ConsoleApplication::starting(function (ConsoleApplication $artisan): void {
                $artisan->resolveCommands([ProcessOverdueComplaintsCommand::class, ReencryptComplaintsCommand::class]);
            });
        }
    }
}
