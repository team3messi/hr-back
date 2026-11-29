<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
/*
 * BYPASS PROBES (clearance, FULL review, security review, 2026-11-22). Target: tests/Security/Clearance/.
 * Written from the plan's rules (V11 audit redaction, P-B11 "who is terminated" hidden from the system admin, the
 * system document type rules (G-31: coded types locked, never visible to managers), "nothing is ever deleted" / Q-CL3
 * "the certificate stays in the file as history") and the item-of-this-clearance rule. Untagged probes that pass are
 * guards; a failing one is a finding and stays tagged.
 */

use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Modules\Documents\Models\DocumentType;
use Modules\Documents\Models\EmployeeDocument;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;

require_once dirname(__DIR__).'/Exports/ExportsSupport.php';

const CLB_TITLE = 'CLBTITLEMARK laptop of Sara';
const CLB_NOTE = 'CLBNOTEMARK checked';

function clbAs(User $u): void
{
    app('auth')->forgetGuards();
    Sanctum::actingAs($u->fresh());
}

function clbTerminate(User $hr, Employee $e): void
{
    clbAs($hr);
    $s = test()->postJson("/api/v1/employees/{$e->id}/terminate", ['terminated_at' => '2026-11-22', 'termination_reason' => 'Restructuring'])->status();
    expect($s)->toBeIn([200, 201], "setup: termination answered {$s}");
}

function clbOf(User $hr, Employee $e): array
{
    clbAs($hr);
    $r = test()->getJson("/api/v1/employees/{$e->id}/clearance");
    expect($r->status())->toBe(200, 'setup: no clearance ('.$r->status().')');

    return (array) $r->json('data');
}

/** Closes every pending item through its flow (custody: storekeeper return; others: HR resolve), then issues the certificate. */
function clbComplete(stdClass $x, User $hr, Employee $e): array
{
    foreach (clbOf($hr, $e)['items'] as $item) {
        if ($item['status'] !== 'pending') {
            continue;
        }
        if ($item['kind'] === 'custody_record') {
            $rec = DB::table('custody_records')->where('id', $item['subject_id'])->first();
            clbAs($x->sk);
            test()->postJson("/api/v1/custody/{$rec->id}/return", ['quantity' => (string) $rec->quantity, 'condition' => 'good', 'file' => UploadedFile::fake()->create('proof.pdf', 10, 'application/pdf')])->assertCreated();

            continue;
        }
        clbAs($hr);
        test()->postJson('/api/v1/clearances/'.clbOf($hr, $e)['id']."/items/{$item['id']}/resolve", ['status' => 'done'])->assertOk();
    }
    $c = clbOf($hr, $e);
    clbAs($hr);
    test()->postJson("/api/v1/clearances/{$c['id']}/certificate")->assertSuccessful();

    return clbOf($hr, $e);
}

function clbAuditBody(User $viewer): string
{
    clbAs($viewer);
    $body = '';
    for ($page = 1; $page <= 50; $page++) {
        $r = test()->getJson("/api/v1/audit-logs?per_page=100&page={$page}");
        expect($r->status())->toBe(200, 'setup: audit-logs answered '.$r->status());
        $body .= (string) $r->getContent();
        if ($page >= (int) $r->json('meta.last_page')) {
            break;
        }
    }

    return $body;
}

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->x = expWorld();
    $this->w = $this->x->w;
    $this->subject = $this->w->employee->employee;
    $this->typeId = (string) DB::table('document_types')->where('code', 'clearance_certificate')->value('id');
    expect($this->typeId)->not->toBe('', 'setup: no clearance_certificate document type');
});

it('CLR bypass (V11): the system admin never reads a manual item\'s title or note in the audit log; HR does', function () {
    clbTerminate($this->w->hr, $this->subject);
    $c = clbOf($this->w->hr, $this->subject);
    clbAs($this->w->hr);
    $this->postJson("/api/v1/clearances/{$c['id']}/items", ['title' => CLB_TITLE, 'note' => CLB_NOTE])->assertCreated();

    $sa = clbAuditBody($this->w->sysadmin);
    expect(str_contains($sa, 'CLBTITLEMARK'))->toBeFalse('CLR: the system admin reads a clearance item title (free text) in the audit log')
        ->and($sa)->not->toContain('CLBNOTEMARK');
    expect(clbAuditBody($this->w->hr))->toContain('CLBTITLEMARK'); // guard: the redaction is for non-HR only
});

it('CLR bypass (P-B11): the system admin cannot tell from the audit log that an employee got a clearance certificate', function () {
    clbTerminate($this->w->hr, $this->subject);
    clbComplete($this->x, $this->w->hr, $this->subject);
    expect(str_contains(clbAuditBody($this->w->sysadmin), $this->typeId))->toBeFalse('CLR: the clearance_certificate document type id is visible to the system admin');
});

it('CLR bypass (G-31): the clearance_certificate type stays hidden from managers; HR cannot flip it visible', function () {
    clbAs($this->w->hr);
    DB::beginTransaction();
    try {
        $this->patchJson("/api/v1/document-types/{$this->typeId}", ['visible_to_manager' => true]);
    } finally {
        DB::commit();
    }
    expect((bool) DB::table('document_types')->where('id', $this->typeId)->value('visible_to_manager'))
        ->toBeFalse('CLR: HR made the clearance certificate type visible to managers');
});

it('CLR bypass: the certificate never reaches the subject\'s department head (system type, not visible to managers)', function () {
    clbTerminate($this->w->hr, $this->subject);
    $done = clbComplete($this->x, $this->w->hr, $this->subject);
    $docId = $done['certificates'][0]['document_id'];
    clbAs($this->w->itManager);
    $r = $this->getJson("/api/v1/employees/{$this->subject->id}/documents?per_page=100");
    expect($r->status() !== 200 || ! str_contains((string) $r->getContent(), $docId))->toBeTrue('CLR: the department head lists the clearance certificate');
});

it('CLR bypass (Q-CL3, nothing deleted): HR cannot delete the archived certificate document', function () {
    clbTerminate($this->w->hr, $this->subject);
    $done = clbComplete($this->x, $this->w->hr, $this->subject);
    $docId = $done['certificates'][0]['document_id'];
    clbAs($this->w->admin); // another HR member (documents.manage)
    DB::beginTransaction();
    try {
        $status = $this->deleteJson("/api/v1/documents/{$docId}")->status();
    } finally {
        DB::commit();
    }
    expect($status >= 200 && $status < 300)->toBeFalse("CLR: DELETE documents/{certificate} answered {$status}")
        ->and(DB::table('employee_documents')->where('id', $docId)->value('deleted_at'))->toBeNull('CLR: the archived certificate was deleted');
});

it('CLR bypass: an item id of ANOTHER clearance is never resolved through this clearance\'s path', function () {
    clbTerminate($this->w->hr, $this->subject);
    clbTerminate($this->w->hr, $this->w->colleague->employee);
    $a = clbOf($this->w->hr, $this->subject);
    $b = clbOf($this->w->hr, $this->w->colleague->employee);
    clbAs($this->w->hr);
    $item = $this->postJson("/api/v1/clearances/{$a['id']}/items", ['title' => 'Key'])->assertCreated()->json('data.id');
    $r = $this->postJson("/api/v1/clearances/{$b['id']}/items/{$item}/resolve", ['status' => 'done']);
    expect($r->status())->toBe(404)
        ->and(DB::table('clearance_items')->where('id', $item)->value('status'))->toBe('pending');
});

// L-CL1 scope (decision, 2026-11-22): EVERY document of a coded system type (thank_you_letter, warning, contract_letter,
// clearance_certificate and any future coded type) is undeletable through the API: 422 for everyone, HR included.
it('CLR bypass (L-CL1 scope): no document of ANY coded system type can be deleted through the API (422, kept)', function () {
    $coded = DB::table('document_types')->whereNotNull('code')->pluck('code', 'id')->all();
    expect(array_key_exists($this->typeId, $coded))->toBeTrue('setup: clearance_certificate is not a coded type');
    $failures = [];
    foreach ($coded as $typeId => $code) {
        $doc = EmployeeDocument::factory()->create(['employee_id' => $this->w->colleague->employee_id, 'document_type_id' => $typeId]);
        foreach (['hr' => $this->w->hr, 'hr2' => $this->w->admin] as $who => $actor) {
            clbAs($actor);
            DB::beginTransaction();
            try {
                $resp = $this->deleteJson("/api/v1/documents/{$doc->id}");
                $status = $resp->status();
            } finally {
                DB::commit();
            }
            $why = $status >= 500 ? ' '.mb_substr((string) $resp->json('message'), 0, 200) : '';
            $deleted = DB::table('employee_documents')->where('id', $doc->id)->value('deleted_at') !== null;
            if ($status !== 422 || $deleted) {
                $failures[] = "{$code} by {$who}: {$status}{$why}".($deleted ? ' (deleted)' : '');
            }
        }
    }
    expect($failures)->toBe([], "L-CL1: coded-type documents deletable:\n".implode("\n", $failures));
});

it('CLR guard (L-CL1 overshoot): an ordinary (uncoded) document is still deletable by HR', function () {
    $type = DB::table('document_types')->whereNull('code')->where('is_active', true)->value('id')
        ?? DocumentType::factory()->create()->id;
    $doc = EmployeeDocument::factory()->create(['employee_id' => $this->w->colleague->employee_id, 'document_type_id' => $type]);
    clbAs($this->w->hr);
    expect($this->deleteJson("/api/v1/documents/{$doc->id}")->status())->toBeIn([200, 204]);
});

it('CLR bypass (L-CL1): HR cannot strip a coded type\'s code (or rename it) to unlock its documents for deletion', function () {
    $doc = EmployeeDocument::factory()->create(['employee_id' => $this->w->colleague->employee_id, 'document_type_id' => $this->typeId]);
    clbAs($this->w->hr);
    foreach ([['code' => null], ['code' => ''], ['code' => 'custom_x'], ['is_active' => false]] as $body) {
        DB::beginTransaction();
        try {
            $this->patchJson("/api/v1/document-types/{$this->typeId}", $body);
        } finally {
            DB::commit();
        }
    }
    expect(DB::table('document_types')->where('id', $this->typeId)->value('code'))->toBe('clearance_certificate', 'L-CL1: HR changed the coded type\'s code');
    DB::beginTransaction();
    try {
        $status = $this->deleteJson("/api/v1/documents/{$doc->id}")->status();
    } finally {
        DB::commit();
    }
    expect($status)->toBe(422)->and(DB::table('employee_documents')->where('id', $doc->id)->value('deleted_at'))->toBeNull();
});

beforeEach(fn () => Storage::fake('local'));
