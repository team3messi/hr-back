<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;
use Modules\Organization\Models\JobTitle;

/*
| V20: two SEPARATE processes grant the CEO seat at the same moment; the database lets exactly one win.
|
| The children only see COMMITTED data, so this test writes through its own connection (outside RefreshDatabase's
| transaction) with raw inserts only. A model save would write audit_logs through the test's own transaction, and
| the cleanup must lock that table. Both children are held at the seat insert (an EXCLUSIVE lock on
| executive_seats) until each has passed every application check, then released together: the race is real.
| Everything committed is removed afterwards. Run on a worker's own test database only.
*/

function seatRaceConnection(): Connection
{
    config(['database.connections.seat_race' => config('database.connections.pgsql')]);

    return DB::connection('seat_race');
}

/**
 * A factory-made (unsaved) model as a raw row, with id and timestamps.
 *
 * @return array<string, mixed>
 */
function seatRaceRow(Model $model, string $id): array
{
    return [...$model->getAttributes(), 'id' => $id, 'created_at' => now(), 'updated_at' => now()];
}

it('lets exactly one of two concurrent `identity:grant-role … ceo` runs take the seat', function () {
    $raw = seatRaceConnection();
    $database = (string) config('database.connections.pgsql.database');

    expect($raw->table('executive_seats')->where('seat', 'ceo')->exists())->toBeFalse(); // a clean test database

    $createdRoles = [];
    $roleIds = [];
    $users = [];
    $employees = [];
    $department = (string) Str::uuid7();
    $jobTitle = (string) Str::uuid7();
    $processes = [];
    $results = [];
    $waiting = 0;
    $activity = [];

    try {
        // The seat roles must exist (committed) for the children; the listeners look up both.
        foreach (['ceo', 'deputy_ceo'] as $name) {
            $id = $raw->table('roles')->where('name', $name)->where('guard_name', 'web')->value('id');
            if ($id === null) {
                $id = $raw->table('roles')->insertGetId(['name' => $name, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
                $createdRoles[] = $id;
            }
            $roleIds[$name] = $id;
        }

        // A seat needs an account linked to an employee (review fix).
        $raw->table('departments')->insert(seatRaceRow(Department::factory()->make(), $department));
        $raw->table('job_titles')->insert(seatRaceRow(JobTitle::factory()->make(), $jobTitle));

        foreach (['race-a', 'race-b'] as $name) {
            $employeeId = (string) Str::uuid7();
            $raw->table('employees')->insert(seatRaceRow(Employee::factory()->make(['department_id' => $department, 'job_title_id' => $jobTitle]), $employeeId));
            $employees[] = $employeeId;

            $id = (string) Str::uuid7();
            $raw->table('users')->insert([
                'id' => $id, 'employee_id' => $employeeId, 'name' => $name, 'email' => "{$name}-{$id}@seat-race.test", 'password' => bcrypt('x'),
                'must_change_password' => false, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $users[$id] = "{$name}-{$id}@seat-race.test";
        }

        $raw->beginTransaction();
        $raw->statement('LOCK TABLE executive_seats IN EXCLUSIVE MODE'); // reads pass, the seat insert waits

        $env = [...getenv(), 'APP_ENV' => 'testing', 'DB_DATABASE' => $database, 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array'];
        foreach ($users as $email) {
            $process = proc_open(
                [PHP_BINARY, base_path('artisan'), 'identity:grant-role', $email, 'ceo', '--no-ansi'],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                base_path(),
                $env,
            );
            expect($process)->toBeResource();
            $processes[] = ['process' => $process, 'pipes' => $pipes];
        }

        // Wait until BOTH children are blocked on the seat (they have passed every application-level check).
        $deadline = microtime(true) + 20;
        do {
            usleep(100_000);
            $raw->statement('SELECT pg_stat_clear_snapshot()'); // inside a transaction the stats view is cached otherwise
            $waiting = (int) $raw->scalar(
                "SELECT count(*) FROM pg_stat_activity WHERE datname = ? AND wait_event_type = 'Lock' AND pid <> pg_backend_pid()",
                [$database],
            );
        } while ($waiting < 2 && microtime(true) < $deadline);

        $raw->statement('SELECT pg_stat_clear_snapshot()');
        $activity = $raw->select(
            'SELECT wait_event_type, wait_event, state, left(query, 80) AS query FROM pg_stat_activity WHERE datname = ? AND pid <> pg_backend_pid()',
            [$database],
        );

        $raw->commit(); // release both at once
    } finally {
        if ($raw->transactionLevel() > 0) {
            $raw->rollBack();
        }

        foreach ($processes as $p) {
            $out = stream_get_contents($p['pipes'][1]).stream_get_contents($p['pipes'][2]);
            fclose($p['pipes'][1]);
            fclose($p['pipes'][2]);
            $results[] = ['code' => proc_close($p['process']), 'out' => $out];
        }

        $holders = $raw->table('executive_seats')->where('seat', 'ceo')->whereIn('user_uuid', array_keys($users))->count();
        $ceoRows = isset($roleIds['ceo']) ? $raw->table('model_has_roles')->where('role_id', $roleIds['ceo'])->whereIn('model_uuid', array_keys($users))->count() : 0;

        // Clean up everything this test committed.
        $raw->table('executive_seats')->whereIn('user_uuid', array_keys($users))->delete();
        $raw->table('model_has_roles')->whereIn('model_uuid', array_keys($users))->delete();
        // audit_logs is append-only (trigger): lifted for this cleanup only, in one transaction, on the test database.
        $raw->transaction(function () use ($raw, $users): void {
            $raw->statement('ALTER TABLE audit_logs DISABLE TRIGGER audit_logs_no_update_delete');
            $raw->table('audit_logs')->whereIn('subject_id', array_keys($users))->delete();
            $raw->statement('ALTER TABLE audit_logs ENABLE TRIGGER audit_logs_no_update_delete');
        });
        $raw->table('notifications')->whereIn('notifiable_id', array_keys($users))->delete();
        $raw->table('users')->whereIn('id', array_keys($users))->delete();
        $raw->table('employees')->whereIn('id', $employees)->delete();
        $raw->table('job_titles')->where('id', $jobTitle)->delete();
        $raw->table('departments')->where('id', $department)->delete();
        $raw->table('roles')->whereIn('id', $createdRoles)->delete();
        $raw->disconnect();
    }

    $codes = array_column($results, 'code');
    sort($codes);
    $loser = collect($results)->firstWhere('code', 1);

    expect($waiting)->toBe(2, 'both children must reach the seat insert: '.json_encode([$activity, $results]))
        ->and($codes)->toBe([0, 1])            // exactly one run succeeded
        ->and($holders)->toBe(1)               // one seat holder
        ->and($ceoRows)->toBe(1)               // the loser's role row was rolled back with its transaction
        ->and($loser['out'] ?? '')->toContain(__('identity.ceo_seat_taken', ['role' => __('identity.roles.ceo').' / '.__('identity.roles.deputy_ceo')]))
        ->and($loser['out'] ?? '')->not->toContain('SQLSTATE'); // a clean message, not a crash
});
