<?php

namespace App\Providers;

use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Modules\Attendance\Models\FingerprintCorrection;
use Modules\Leave\Models\LeaveRequest;
use Modules\Requests\Models\AdministrativeNeed;
use Modules\Requests\Models\FaultReport;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Stable names for polymorphic request subjects (approval instances, attachments, audit log), so the
        // database and the API don't depend on PHP class names. Not enforced: Phase 1 models keep their class names.
        Relation::morphMap([
            'leave_request' => LeaveRequest::class,
            'administrative_need' => AdministrativeNeed::class,
            'fault_report' => FaultReport::class,
            'fingerprint_correction' => FingerprintCorrection::class,
            // Phase 4 (class-name strings: the models are being written in parallel).
            'custody_record' => 'Modules\\Custody\\Models\\CustodyRecord',
            'custody_return' => 'Modules\\Custody\\Models\\CustodyReturn',
            'custody_write_off' => 'Modules\\Custody\\Models\\CustodyWriteOff',
            'inventory_count' => 'Modules\\Custody\\Models\\InventoryCount',
            'store_item' => 'Modules\\Store\\Models\\StoreItem',
            'item_request' => 'Modules\\Store\\Models\\ItemRequest',
            'handover' => 'Modules\\Store\\Models\\Handover',
            'store_category' => 'Modules\\Store\\Models\\StoreCategory',
        ]);

        // Password rules (agreed P8): at least 8 characters, one letter and one number.
        Password::defaults(fn () => Password::min(8)->letters()->numbers());

        // API docs (/docs/api) are the contract with hr-front: open everywhere except production (agreed F1).
        Gate::define('viewApiDocs', fn (mixed $user = null): bool => ! $this->app->isProduction());
    }
}
