<?php

declare(strict_types=1);

namespace Modules\Shared\Console;

use Database\Seeders\DemoOrganizationSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Identity\Models\User;

/**
 * Rebuilds the LOCAL demo from scratch (owner request 2026-11-24): migrate:fresh, the base seed and the demo seed, after
 * wiping the local private disk. Refuses outside APP_ENV=local, on any test database (hr_test*) and on a database with
 * active accounts outside @demo.test (real data); asks first unless --force. Stops before touching anything when the complaints key is missing (demo complaints are encrypted with it).
 */
final class DemoResetCommand extends Command
{
    protected $signature = 'hr:demo-reset {--force : Skip the confirmation}';

    protected $description = 'LOCAL ONLY: wipe the database and private files, then load the demo organization and data';

    public function handle(): int
    {
        if (! app()->environment('local')) {
            $this->error('hr:demo-reset runs only with APP_ENV=local.');

            return self::FAILURE;
        }

        $real = $this->realAccounts();

        if ($real !== []) {
            $this->error('hr:demo-reset refuses to run: this database has '.count($real).' active account(s) outside @demo.test ('
                .implode(', ', array_slice($real, 0, 5)).(count($real) > 5 ? ', …' : '').'). It looks like real data; disable those accounts first if it is a demo copy.');

            return self::FAILURE;
        }

        $database = DB::connection()->getDatabaseName();

        if (str_starts_with($database, 'hr_test')) {
            $this->error("hr:demo-reset never runs on a test database ({$database}).");

            return self::FAILURE;
        }

        if (! $this->complaintsKeyConfigured()) {
            $this->error('HR_COMPLAINTS_KEY (or HR_COMPLAINTS_KEY_FILE) is not set: the demo complaints need it. Set it in .env (php -r "echo \'base64:\'.base64_encode(random_bytes(32));"), then run again.');

            return self::FAILURE;
        }

        if (! $this->option('force') && ! $this->confirm("This ERASES the database \"{$database}\" and every file on the local private disk. Continue?")) {
            $this->line('Nothing changed.');

            return self::FAILURE;
        }

        $disk = Storage::disk('local');

        foreach ($disk->directories() as $directory) {
            $disk->deleteDirectory($directory);
        }

        $disk->delete(array_filter($disk->files(), fn (string $file): bool => ! str_starts_with(basename($file), '.')));

        $this->call('migrate:fresh', ['--force' => true]);
        $this->call('db:seed', ['--force' => true]);

        $this->newLine();
        $this->info('Demo ready. Every account signs in with the password "'.DemoOrganizationSeeder::PASSWORD.'" (email or employee number).');
        $this->table(['Email', 'Employee no.', 'Roles', 'Department', 'Heads'], DemoOrganizationSeeder::logins());

        return self::SUCCESS;
    }

    /**
     * Active accounts that are not demo accounts (no email, or any email outside @demo.test), except the initial system
     * admin the base seed recreates from HR_ADMIN_EMAIL on every reset.
     *
     * @return list<string>
     */
    private function realAccounts(): array
    {
        $initial = config('hr.initial_admin.email');

        // L-DEMO2: an account without an email (sign-in by employee number) is real data too.
        return array_values(User::query()
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('email')->orWhereRaw("lower(email) not like '%@demo.test'"))
            ->when(is_string($initial) && $initial !== '', fn ($q) => $q->where(fn ($e) => $e->whereNull('email')->orWhereRaw('lower(email) <> ?', [mb_strtolower($initial)])))
            ->orderBy('email')
            ->get(['email', 'name'])
            ->map(fn (User $user): string => $user->email ?? __('(no email: :name)', ['name' => $user->name]))
            ->all());
    }

    private function complaintsKeyConfigured(): bool
    {
        $key = config('hr.complaints.key');
        $file = config('hr.complaints.key_file');

        return (is_string($key) && $key !== '') || (is_string($file) && $file !== '');
    }
}
