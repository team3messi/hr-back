<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;

/**
 * Creates the first system_admin account from HR_ADMIN_* environment variables.
 * Skipped if they are not set or the account already exists. The password must be changed at first login.
 */
class InitialAdminSeeder extends Seeder
{
    public function run(): void
    {
        /** @var array{name: string, email: ?string, password: ?string} $admin */
        $admin = config('hr.initial_admin');

        if (blank($admin['email']) || blank($admin['password'])) {
            $this->command?->warn('HR_ADMIN_EMAIL / HR_ADMIN_PASSWORD not set: initial system_admin not created.');

            return;
        }

        if (User::query()->where('email', $admin['email'])->exists()) {
            return;
        }

        $user = User::query()->create([
            'name' => $admin['name'],
            'email' => $admin['email'],
            'password' => $admin['password'],
            'must_change_password' => false, // V36
            'is_active' => true,
        ]);

        $user->assignRole(Role::SystemAdmin->value);
    }
}
