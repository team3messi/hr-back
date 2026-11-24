<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Production-safe seed (agreed Q44): roles & permissions, default company schedule,
     * first system_admin. Real departments and employees are created by HR in the app.
     */
    public function run(): void
    {
        $this->call([
            RolesAndPermissionsSeeder::class,
            DefaultScheduleSeeder::class,
            LeaveSetupSeeder::class,
            HrContentSeeder::class,
            InitialAdminSeeder::class,
        ]);

        if (app()->environment('local')) {
            // Realistic local demo (5 departments, data in every module), driven by the real actions; never in production.
            $this->call(DemoScenarioSeeder::class);
        }
    }
}
