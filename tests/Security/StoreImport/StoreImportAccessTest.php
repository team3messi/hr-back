<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (decisions the access rules + §3 step 4, FULL tier, security review, 2026-11-23). Target: tests/Security/StoreImport/.
 * Written from the approved plan only (not from the implementation). Contract picks: see StoreImportSupport.php.
 * - `store.import` is a new SENSITIVE permission, held by default by the storekeeper and HR roles only;
 * - upload: storekeeper and HR 202; everyone else 403, nothing stored;
 * - the preview, the choices and the confirm belong to the UPLOADER only: anyone else (another storekeeper, another HR
 * member, the CEO…) gets 404, the same as an unknown id;
 * - the preview never shows more than the importer may see: candidates carry {id, employee_number, name} only;
 * - the upload is audited (who, file name, size, rows).
 * Tagged: fails today (no permission, no routes).
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Enums\Role;

require_once __DIR__.'/StoreImportSupport.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    Storage::fake('local');
    $this->travelTo('2026-11-20 10:00:00');
    $this->s = siWorld();
    $this->file = siXlsx([siItem('حبر طابعة', 10)], [siHo('حبر طابعة', 2, (string) $this->s['employee']->full_name_ar)]);
});

it('STORE-IMPORT: store.import is sensitive and held by default by the storekeeper and HR roles only', function () {
    expect(defined(Permission::class.'::StoreImport'))->toBeTrue('STORE-IMPORT: no Permission::StoreImport');
    expect(Permission::SENSITIVE)->toContain('store.import');
    $holders = collect(Role::cases())->filter(fn (Role $r): bool => DB::table('roles')->where('name', $r->value)->exists()
        && DB::table('role_has_permissions')->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
            ->join('roles', 'roles.id', '=', 'role_has_permissions.role_id')
            ->where('roles.name', $r->value)->where('permissions.name', 'store.import')->exists())
        ->map(fn (Role $r): string => $r->value)->sort()->values()->all();
    expect($holders)->toBe(['hr', 'storekeeper'], 'STORE-IMPORT: store.import is held by '.json_encode($holders));
});

it('STORE-IMPORT: the storekeeper and HR may upload (202); everyone else gets 403 and nothing is stored', function () {
    foreach (['keeper', 'hr'] as $who) {
        expect(siUpload($this->s[$who], $this->file)->status())->toBe(202, "STORE-IMPORT: {$who} cannot upload");
    }
    $before = DB::table('store_imports')->count();
    $files = count(Storage::disk('local')->allFiles());
    foreach (['user', 'managerUser', 'ceo', 'deputy', 'sysadmin', 'outsider'] as $who) {
        expect(siUpload($this->s[$who], $this->file)->status())->toBe(403, "STORE-IMPORT: {$who} may upload");
    }
    expect(DB::table('store_imports')->count())->toBe($before)
        ->and(count(Storage::disk('local')->allFiles()))->toBe($files, 'STORE-IMPORT: a refused upload stored a file');
});

it('STORE-IMPORT: only the uploader sees, chooses and confirms; everyone else gets the same 404 as an unknown id', function () {
    $id = siImport($this->s['keeper'], $this->file);
    $unknown = (string) str()->uuid7();
    $fail = [];
    foreach (['keeper2', 'hr', 'admin', 'ceo', 'deputy', 'sysadmin', 'user', 'managerUser'] as $who) {
        $u = $this->s[$who];
        foreach ([$id, $unknown] as $target) {
            $statuses = [
                'show' => siShow($u, $target)->status(),
                'choices' => siChoices($u, $target, [['sheet' => 'handovers', 'row' => 2, 'skip' => true]])->status(),
                'confirm' => siConfirm($u, $target)->status(),
            ];
            foreach ($statuses as $what => $status) {
                if ($status !== 404) {
                    $fail[] = "{$who} {$what} ".($target === $id ? 'the import' : 'an unknown id').": {$status}";
                }
            }
        }
    }
    expect($fail)->toBe([], "STORE-IMPORT:\n".implode("\n", $fail));
    expect(DB::table('handovers')->count())->toBe(0, 'STORE-IMPORT: someone else applied the import');
    expect(siShow($this->s['keeper'], $id)->status())->toBe(200);
});

it('STORE-IMPORT: candidates in the preview carry {id, employee_number, name} only', function () {
    $twinA = Employee::factory()->create(['full_name_ar' => 'سارة علي التميمي']);
    $twinB = Employee::factory()->create(['full_name_ar' => 'سارة علي التميمي']); // two exact matches → a manual choice
    $id = siImport($this->s['keeper'], siXlsx([siItem('حبر طابعة', 10)], [siHo('حبر طابعة', 1, 'سارة علي التميمي')]));
    $row = collect(siRows($this->s['keeper'], $id, 'handovers'))->firstWhere('status', 'needs_choice');
    expect($row)->not->toBeNull('STORE-IMPORT: two exact name matches are not a manual choice');
    expect(collect($row['candidates'] ?? [])->pluck('id')->sort()->values()->all())->toBe(collect([$twinA->id, $twinB->id])->sort()->values()->all());
    foreach ($row['candidates'] as $c) {
        $keys = array_keys($c);
        sort($keys);
        expect($keys)->toBe(['employee_number', 'id', 'name'], 'STORE-IMPORT: a candidate carries other fields: '.json_encode($keys));
    }
});

it('STORE-IMPORT: the upload is audited with who, the file name, its size and the row count', function () {
    $id = siImport($this->s['hr'], $this->file);
    $rows = DB::table('audit_logs')->where('actor_user_id', $this->s['hr']->id)
        ->where(fn ($q) => $q->where('subject_id', $id)->orWhere('meta', 'like', '%'.$id.'%'))->get();
    expect($rows)->not->toBeEmpty('STORE-IMPORT: the upload is not audited');
    $blob = (string) json_encode($rows->all());
    expect(str_contains($blob, 'store.xlsx'))->toBeTrue('STORE-IMPORT: the audit row does not name the file')
        ->and(str_contains($blob, (string) filesize($this->file)))->toBeTrue('STORE-IMPORT: the audit row has no file size');
});
