<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC (Phase 10, Low). Target: tests/Security/Identity/. G-23 (Low): the V11 redaction of
 * AuditLogResource misses two meta keys, so the system admin reads them in GET /audit-logs:
 *   - `login` on login_failed / login_throttled rows: the raw string typed in the login field (it can be a password typed
 *     into the wrong field) (Identity/Actions/Login.php fail() / throttled());
 *   - `file` on document_downloaded rows: the contract's original file name (Employees/Actions/DownloadContractFile.php).
 * SAFE behaviour (V11): a viewer without the hr role never sees either value: the raw attempted login and the original
 * file name do not appear anywhere in the audit-log JSON served to the system admin (hidden, dropped or renamed to a
 * redacted key, any of these). HR still sees them (guard).
 * Tagged tests FAIL today: the values are returned verbatim in `meta`.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Actions\DownloadContractFile;
use Modules\Employees\Models\Contract;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();
});

function g23AuditJson($test, $viewer, string $action): string
{
    app('auth')->forgetGuards();
    Sanctum::actingAs($viewer);
    $rows = $test->getJson("/api/v1/audit-logs?action={$action}")->assertOk()->json('data');
    expect($rows)->not->toBeEmpty("setup: no {$action} audit row");

    return json_encode($rows, JSON_UNESCAPED_UNICODE) ?: '';
}

it('G-23: the system admin cannot read the raw attempted login of a failed login', function () {
    $typed = 'Tr0ub4dor&3-typed-in-the-login-field';
    $this->withoutToken()->postJson('/api/v1/auth/login', ['login' => $typed, 'password' => 'whatever1'])->assertUnprocessable();

    expect(str_contains(g23AuditJson($this, $this->w->sysadmin, 'login_failed'), $typed))
        ->toBeFalse('G-23: the raw attempted login is visible to the system admin');
});

it('G-23: the system admin cannot read the original file name of a downloaded contract', function () {
    Storage::fake('local');
    Storage::disk('local')->put('contracts/g23.pdf', "%PDF-1.4\nx\n%%EOF");
    $contract = Contract::factory()->create([
        'employee_id' => $this->w->employee->employee_id,
        'file_path' => 'contracts/g23.pdf',
        'file_original_name' => 'Ahmad_Salary_Cut_Contract_2026.pdf',
    ]);
    app(DownloadContractFile::class)->handle($contract, $this->w->hr->id);

    expect(str_contains(g23AuditJson($this, $this->w->sysadmin, 'document_downloaded'), 'Ahmad_Salary_Cut_Contract_2026'))
        ->toBeFalse('G-23: the contract\'s original file name is visible to the system admin');
});

it('G-23 guard: HR still sees the attempted login in full', function () {
    $typed = 'someone@unknown.test';
    $this->withoutToken()->postJson('/api/v1/auth/login', ['login' => $typed, 'password' => 'whatever1'])->assertUnprocessable();

    expect(str_contains(g23AuditJson($this, $this->w->hr, 'login_failed'), $typed))->toBeTrue();
});
