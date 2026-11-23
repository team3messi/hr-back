<?php

declare(strict_types=1);

/*
 * BYPASS PROBES (store-workbook import, FULL review of S1–S4, security review, 2026-11-23). Target: tests/Security/StoreImport/.
 * Untagged probes that pass are guards; a failing probe is a finding and stays tagged.
 * (A) the uploader loses store.import between the preview and the confirm → refused, nothing written (sync path);
 * (B) M-12 analogue: a QUEUED apply (> 1,000 rows) re-checks the uploader when the job runs; revoked meanwhile → nothing;
 * (C) XXE: an external entity in the workbook XML is never resolved (no local file content reaches a stored or shown value);
 * (D) choices naming a terminated employee / an unknown department are refused or flagged, never applied silently;
 * (E) a dispute's uphold-transfer never moves the custody to the deciding HR member (H-04 / G-11: never to oneself);
 * (F) a decided dispute cannot be decided again; (G) an applied import takes no further choices or confirm.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;
use Modules\Store\Jobs\ApplyStoreImportJob;
use Modules\Store\Models\StoreItem;
use Spatie\Permission\PermissionRegistrar;

require_once __DIR__.'/StoreImportSupport.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    Storage::fake('local');
    $this->travelTo('2026-11-01 09:00:00');
    $this->s = siWorld();
    $this->chair = StoreItem::factory()->returnable()->create(['name_ar' => 'كرسي مكتب']);
    stStock($this->chair, '10');
    $this->travelTo('2026-11-20 10:00:00');
    $this->who = (string) $this->s['employee']->full_name_ar;
});

it('BYPASS (A): the uploader loses store.import after the preview → the confirm is refused and nothing is written', function () {
    $id = siImport($this->s['keeper'], siXlsx([siItem('دبابيس', 5)], [siHo('كرسي مكتب', 1, $this->who)]));
    $this->s['keeper']->removeRole('storekeeper');
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $footprint = siFootprint();
    expect(siConfirm($this->s['keeper'], $id)->status())->toBeIn([403, 404])
        ->and(siFootprint())->toBe($footprint);
});

it('BYPASS (B): a queued apply re-checks the uploader when the job runs; revoked meanwhile → nothing is applied', function () {
    $rows = array_map(fn (int $i): array => siItem("مادة كبيرة {$i}", 1), range(1, 1001));
    $id = (string) siUpload($this->s['keeper'], siXlsx($rows))->assertStatus(202)->json('data.id');
    expect(siShow($this->s['keeper'], $id)->json('data.status'))->toBe('preview_ready', 'setup: the 1,001-row preview is not ready (sync queue)');
    Queue::fake();
    expect(siConfirm($this->s['keeper'], $id)->status())->toBeIn([200, 202]);
    Queue::assertPushed(ApplyStoreImportJob::class);
    $this->s['keeper']->removeRole('storekeeper');
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $footprint = siFootprint();
    app()->call([new ApplyStoreImportJob($id), 'handle']);
    expect(siFootprint())->toBe($footprint, 'BYPASS (B): the queued apply ran for an uploader who lost store.import');
});

it('BYPASS (C): an external XML entity in the workbook is never resolved', function () {
    $path = siXlsx([siItem('XXEPLACEHOLDER', 1)]);
    $zip = new ZipArchive;
    $zip->open($path);
    $name = 'xl/worksheets/sheet1.xml';
    $xml = (string) $zip->getFromName($name);
    $xml = preg_replace('/^<\?xml[^>]*\?>/', '$0<!DOCTYPE x [<!ENTITY xxe SYSTEM "file:///etc/passwd">]>', $xml, 1) ?? $xml;
    $zip->addFromString($name, str_replace('XXEPLACEHOLDER', '&xxe;', $xml));
    $zip->close();
    $r = siUpload($this->s['keeper'], $path);
    $body = (string) $r->getContent().(string) ($r->status() === 202 ? siShow($this->s['keeper'], (string) $r->json('data.id'))->getContent() : '');
    expect(str_contains($body, 'root:'))->toBeFalse('BYPASS (C): /etc/passwd reached the preview')
        ->and(str_contains((string) json_encode(DB::table('store_import_rows')->get()->all()), 'root:') || DB::table('store_items')->where('name_ar', 'like', '%root:%')->exists())->toBeFalse();
});

it('BYPASS (D): a choice naming a terminated employee or an inactive department is refused or flagged, never silently applied', function () {
    $gone = Employee::factory()->create(['status' => 'terminated', 'terminated_at' => '2026-10-01', 'full_name_ar' => 'موظف سابق']);
    $id = siImport($this->s['keeper'], siXlsx(null, [siHo('كرسي مكتب', 1, 'اسم لا يطابق أحداً')]));
    $r = siChoices($this->s['keeper'], $id, [['sheet' => 'handovers', 'row' => 2, 'employee_id' => $gone->id]]);
    expect($r->status() === 422 || siRowStatus($this->s['keeper'], $id, 'handovers', 2) === 'warning')
        ->toBeTrue('BYPASS (D): choosing a terminated employee is neither refused nor flagged');
    $inactive = Department::factory()->create(['is_active' => false]);
    expect(siChoices($this->s['keeper'], $id, [['sheet' => 'handovers', 'row' => 2, 'department_id' => $inactive->id]])->status())->toBe(422);
});

it('BYPASS (E, F, G): uphold-transfer never to the decider; a decided dispute is final; an applied import is closed', function () {
    $id = siImport($this->s['keeper'], siXlsx(null, [siHo('كرسي مكتب', 1, $this->who)]));
    expect(siConfirm($this->s['keeper'], $id)->status())->toBe(200);
    expect(siChoices($this->s['keeper'], $id, [['sheet' => 'handovers', 'row' => 2, 'skip' => true]])->status())->toBeIn([404, 409, 422], 'BYPASS (G): choices on an applied import');
    expect(siConfirm($this->s['keeper'], $id)->status())->toBeIn([404, 409, 422], 'BYPASS (G): a second confirm');
    expect(DB::table('handovers')->count())->toBe(1, 'BYPASS (G): the import was applied twice');

    $records = DB::table('custody_records')->where('holder_employee_id', $this->s['employee']->id)->where('status', 'open')->pluck('id')->all();
    siAs($this->s['user']);
    $dispute = (string) $this->postJson('/api/v1/custody/import-disputes', ['import_id' => $id, 'custody_record_ids' => $records, 'reason' => 'Not mine'])->assertCreated()->json('data.id');
    siAs($this->s['hr']);
    $toSelf = $this->postJson("/api/v1/custody/import-disputes/{$dispute}/uphold", ['note' => 'mine', 'action' => 'transfer', 'holder_type' => 'employee', 'holder_id' => $this->s['hr']->employee_id]);
    expect($toSelf->status())->toBeIn([403, 422], 'BYPASS (E): the decider transferred the disputed custody to itself')
        ->and(DB::table('custody_records')->where('holder_employee_id', $this->s['hr']->employee_id)->where('item_id', $this->chair->id)->exists())->toBeFalse();
    $this->postJson("/api/v1/custody/import-disputes/{$dispute}/reject", ['note' => 'stands'])->assertOk();
    siAs($this->s['admin']);
    expect($this->postJson("/api/v1/custody/import-disputes/{$dispute}/uphold", ['note' => 'x', 'action' => 'close'])->status())->toBeIn([404, 409, 422], 'BYPASS (F): a decided dispute was decided again');
});
