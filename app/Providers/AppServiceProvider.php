<?php

namespace App\Providers;

use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Modules\Attendance\Models\FingerprintCorrection;
use Modules\Identity\Rules\NotKnownDefaultPassword;
use Modules\Leave\Models\LeaveRequest;
use Modules\Requests\Models\AdministrativeNeed;
use Modules\Requests\Models\FaultReport;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Go-live H1: trust X-Forwarded-* only from the configured proxies (never '*').
        $proxies = config()->array('hr.trusted_proxies');
        if ($proxies !== []) {
            TrustProxies::at($proxies);
        }

        // Go-live M3: /up checks the database (and, when configured, the scheduler heartbeat).
        Event::listen(DiagnosingHealth::class, function (): void {
            DB::select('select 1');

            $maxMinutes = config()->integer('hr.health_scheduler_max_minutes');
            if ($maxMinutes > 0) {
                $lastRun = Cache::get('scheduler:last_run');
                if (! is_int($lastRun) || $lastRun < now()->subMinutes($maxMinutes)->getTimestamp()) {
                    throw new RuntimeException('The scheduler has not run recently.');
                }
            }
        });

        // Stable names for polymorphic request subjects (approval instances, attachments, audit log), so the
        // database and the API don't depend on PHP class names. Not enforced: the foundation models keep their class names.
        Relation::morphMap([
            'leave_request' => LeaveRequest::class,
            'administrative_need' => AdministrativeNeed::class,
            'fault_report' => FaultReport::class,
            'fingerprint_correction' => FingerprintCorrection::class,
            // Store and custody (class-name strings).
            'custody_record' => 'Modules\\Custody\\Models\\CustodyRecord',
            'custody_return' => 'Modules\\Custody\\Models\\CustodyReturn',
            'custody_write_off' => 'Modules\\Custody\\Models\\CustodyWriteOff',
            'inventory_count' => 'Modules\\Custody\\Models\\InventoryCount',
            'store_item' => 'Modules\\Store\\Models\\StoreItem',
            'item_request' => 'Modules\\Store\\Models\\ItemRequest',
            'handover' => 'Modules\\Store\\Models\\Handover',
            'store_category' => 'Modules\\Store\\Models\\StoreCategory',
            // Letters, contracts, circulars and memos
            'thank_you_letter' => 'Modules\\Letters\\Models\\ThankYouLetter',
            'warning' => 'Modules\\Letters\\Models\\Warning',
            'letter_template' => 'Modules\\Letters\\Models\\LetterTemplate',
            'circular' => 'Modules\\Circulars\\Models\\Circular',
            'memo' => 'Modules\\Memos\\Models\\Memo',
            'issue' => 'Modules\\Memos\\Models\\Issue',
            'contract_renewal_case' => 'Modules\\Contracts\\Models\\ContractRenewalCase',
            'employee_evaluation' => 'Modules\\Performance\\Models\\EmployeeEvaluation',
            'evaluation_criterion' => 'Modules\\Performance\\Models\\EvaluationCriterion',
            'performance_cycle' => 'Modules\\Performance\\Models\\PerformanceCycle',
            'department_report' => 'Modules\\DepartmentReports\\Models\\DepartmentReport',
        ]);

        // Password rules (agreed P8): at least 8 characters, one letter and one number; never a known default one (RC-05).
        Password::defaults(fn () => Password::min(8)->letters()->numbers()->rules([new NotKnownDefaultPassword]));

        // API docs (/docs/api) are the contract with hr-front: open everywhere except production (agreed F1).
        Gate::define('viewApiDocs', fn (mixed $user = null): bool => ! $this->app->isProduction());
    }
}
