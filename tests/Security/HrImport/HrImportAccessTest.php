<?php

declare(strict_types=1);

/*
 * SECURITY SPEC: HR go-live imports, access and audit (owner request, 2026-11-24; FULL tier, security review). Specs
 * first. The contract picks are in HrImportSupport.php.
 * Pins:
 *  (a) the permission hr_imports.manage exists, is SENSITIVE (CEO-only to add or remove) and HR holds it by default
 *      (no other role does); only holders reach the template and upload endpoints of every kind: an employee, a head,
 *      the CEO, the Deputy, the system admin and a storekeeper get 403 and nothing is stored;
 *  (a) like the store import, only the uploader (while it holds the permission) reads, chooses and confirms: another
 *      HR member, the CEO or anyone else gets the same 404 as an unknown id; an uploader who lost the permission gets
 *      403 / 404 and nothing is written;
 *  (a) the template of each kind is an xlsx with the picked sheet name and header row;
 *  (e) audit: the upload and the apply are audited (actor, kind, file name, row counts); no cell value (name, phone,
 *      email, salary) in the import's own audit rows (hr_import.*); the contract rows an import creates follow F6: the
 *      system admin's GET audit-logs shows their salary as "[hidden]" (narrowed 2026-11-24 to keep F6 unchanged).
 * Tagged: fails today (no hr-imports routes, no permission).
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Employees\Models\Contract;
use Modules\Identity\Enums\Permission;
use OpenSpout\Reader\XLSX\Reader;
use Spatie\Permission\Models\Role as SpatieRole;

require_once __DIR__.'/HrImportSupport.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-24 10:00:00');
    $this->x = hiWorld();
});

/** A small valid file per kind (for the access checks). */
function hiSample(stdClass $x, string $kind): array
{
    return match ($kind) {
        'employees' => [hiXlsx('employees', [hiEmp('IMP-'.Str::random(5), 'OPS', 'محاسب استيراد')]), []],
        'opening-balances' => [hiXlsx('opening-balances', [hiBal(hiNumber($x->w->employee), 'سنوية استيراد', 10)]), ['as_of' => '2026-11-30']],
        'contracts' => [hiXlsx('contracts', [hiCon(hiNumber($x->w->colleague), '2027-01-01', '2027-12-31', 5000)]), []],
    };
}

it('HR-IMPORT (a): hr_imports.manage exists, is sensitive, and only the hr role holds it by default', function () {
    $p = Permission::tryFrom(HI_PERMISSION);
    expect($p)->not->toBeNull('HR-IMPORT (a): the permission '.HI_PERMISSION.' does not exist')
        ->and($p?->isSensitive())->toBeTrue('HR-IMPORT (a): '.HI_PERMISSION.' is not sensitive (it creates employees, accounts and salaries)');
    foreach (SpatieRole::all() as $role) {
        expect($role->hasPermissionTo(HI_PERMISSION))->toBe($role->name === 'hr', "HR-IMPORT (a): role {$role->name}");
    }
});

it('HR-IMPORT (a): only holders reach the template and upload of every kind; everyone else 403, nothing stored', function (string $kind) {
    $x = $this->x;
    [$path, $extra] = hiSample($x, $kind);
    hiAs($x->w->hr);
    expect($this->get("/api/v1/hr-imports/{$kind}/template")->status())->toBe(200, "HR-IMPORT (a) {$kind}: HR cannot download the template");
    expect(hiUpload($x->w->hr, $kind, $path, $extra)->status())->toBe(202, "HR-IMPORT (a) {$kind}: HR cannot upload");

    foreach (['employee' => $x->w->employee, 'head' => $x->w->itManager, 'ceo' => $x->w->ceo, 'deputy' => $x->w->deputy, 'system admin' => $x->w->sysadmin, 'storekeeper' => $x->keeper] as $label => $u) {
        $audits = DB::table('audit_logs')->count();
        hiAs($u);
        expect($this->getJson("/api/v1/hr-imports/{$kind}/template")->status())->toBe(403, "HR-IMPORT (a) {$kind}: {$label} got the template");
        expect(hiUpload($u, $kind, $path, $extra)->status())->toBe(403, "HR-IMPORT (a) {$kind}: {$label} uploaded")
            ->and(DB::table('audit_logs')->count())->toBe($audits, "HR-IMPORT (a) {$kind}: {$label}'s refused upload left a trace");
    }
})->with(['employees', 'opening-balances', 'contracts']);

it('HR-IMPORT (a): only the uploader reads, chooses and confirms; anyone else gets the same 404 as an unknown id', function () {
    $x = $this->x;
    [$path] = hiSample($x, 'employees');
    $id = hiImport($x->w->hr, 'employees', $path);
    $unknown = (string) Str::uuid7();
    $before = hiFootprint();
    foreach (['other HR member' => $x->hr2, 'ceo' => $x->w->ceo, 'deputy' => $x->w->deputy, 'system admin' => $x->w->sysadmin, 'employee' => $x->w->employee] as $label => $u) {
        expect(hiShow($u, $id)->status())->toBe(404, "HR-IMPORT (a): {$label} reads another's import")
            ->and(hiShow($u, $unknown)->status())->toBeIn([403, 404])
            ->and(hiChoices($u, $id, [['row' => 2, 'action' => 'skip']])->status())->toBe(404, "HR-IMPORT (a): {$label} chooses on another's import")
            ->and(hiConfirm($u, $id)->status())->toBe(404, "HR-IMPORT (a): {$label} confirms another's import");
    }
    expect(hiFootprint())->toBe($before, 'HR-IMPORT (a): someone else wrote through the import');

    // The uploader loses the permission: no more access, nothing written.
    $x->w->hr->syncRoles(['employee']);
    expect(hiConfirm($x->w->hr, $id)->status())->toBeIn([403, 404], 'HR-IMPORT (a): an uploader without the permission confirmed')
        ->and(hiFootprint())->toBe($before);
});

it('HR-IMPORT (a): each template is an xlsx with the picked sheet and header row', function (string $kind) {
    hiAs($this->x->w->hr);
    $r = $this->get("/api/v1/hr-imports/{$kind}/template");
    expect($r->status())->toBe(200, "HR-IMPORT {$kind}: template answered ".$r->status());
    $path = sys_get_temp_dir().'/hi-tpl-'.bin2hex(random_bytes(4)).'.xlsx';
    file_put_contents($path, $r->streamedContent() ?: $r->getContent());
    $reader = new Reader;
    $reader->open($path);
    $found = null;
    foreach ($reader->getSheetIterator() as $sheet) {
        if ($sheet->getName() === HI_SHEETS[$kind]) {
            foreach ($sheet->getRowIterator() as $row) {
                $found = array_values(array_filter(array_map(fn ($c) => trim((string) $c), $row->toArray()), fn ($v) => $v !== ''));
                break;
            }
        }
    }
    $reader->close();
    expect($found)->toBe(HI_HEADERS[$kind], "HR-IMPORT {$kind}: the template's sheet or headers differ");
})->with(['employees', 'opening-balances', 'contracts']);

it('HR-IMPORT (e): upload and apply are audited with counts; no cell value in the import audit; imported salaries [hidden] for the system admin (F6)', function () {
    $x = $this->x;
    $seen = DB::table('audit_logs')->pluck('id')->all();
    $number = 'IMP-'.Str::random(5);
    $empId = hiImport($x->w->hr, 'employees', hiXlsx('employees', [hiEmp($number, 'OPS', 'محاسب استيراد', ['الجوال' => '0555123987', 'البريد الإلكتروني' => 'secret.person@example.test'])]));
    expect(hiConfirm($x->w->hr, $empId)->status())->toBe(200, 'setup: the employee import was not applied');
    $conId = hiImport($x->w->hr, 'contracts', hiXlsx('contracts', [hiCon($number, '2026-01-01', '2026-12-31', 98765.43)]));
    expect(hiConfirm($x->w->hr, $conId)->status())->toBe(200, 'setup: the contract import was not applied');

    $rows = DB::table('audit_logs')->whereNotIn('id', $seen)->get();
    $own = $rows->filter(fn ($r) => str_starts_with((string) $r->action, 'hr_import'));
    foreach (['hr_import.uploaded', 'hr_import.applied'] as $action) {
        expect($own->where('action', $action)->count())->toBe(2, "HR-IMPORT (e): {$action} is not written once per import");
    }
    foreach ($own as $row) {
        $meta = json_decode((string) $row->meta, true) ?: [];
        expect($row->actor_user_id)->toBe($x->w->hr->id)
            ->and($meta['kind'] ?? null)->toBeIn(['employees', 'contracts'])
            ->and($meta['file_name'] ?? null)->toBe('import.xlsx')
            ->and($meta['rows_total'] ?? null)->toBe(1);
        $text = json_encode($row, JSON_UNESCAPED_UNICODE);
        foreach (['موظف '.$number, '0555123987', 'secret.person@example.test', '98765'] as $value) {
            expect(str_contains($text, $value))->toBeFalse("HR-IMPORT (e): the import audit row carries a cell value ({$value})");
        }
    }
    // F6 (decided): the contract's own audit rows may hold the salary for HR, but the system admin reads it "[hidden]".
    $contract = Contract::query()->whereHas('employee', fn ($q) => $q->where('employee_number', $number))->firstOrFail();
    hiAs($x->w->sysadmin);
    $sys = collect($this->getJson("/api/v1/audit-logs?subject_id={$contract->id}")->assertOk()->json('data'));
    expect($sys)->not->toBeEmpty('HR-IMPORT (e): the imported contract is not audited')
        ->and(str_contains(json_encode($sys->all()) ?: '', '98765'))->toBeFalse('HR-IMPORT (e): the system admin reads the imported salary in the audit log')
        ->and($sys->contains(fn (array $r): bool => ($r['new_values']['salary'] ?? null) === '[hidden]'))->toBeTrue('HR-IMPORT (e): no "[hidden]" salary for the system admin (F6)');
});
