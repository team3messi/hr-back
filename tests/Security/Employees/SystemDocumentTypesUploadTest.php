<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (owner decision #14, FULL tier, security review, 2026-11-23). Target: tests/Security/Employees/.
 * SYSTEM document types (the coded ones: warning, clearance_certificate, thank_you_letter, contract_letter,
 * training_certificate, and any future coded type) are produced by the application only:
 *  - a manual upload into one via POST employees/{id}/documents → 422, nothing stored (no row, no file left);
 *  - an ordinary (uncoded) type still uploads (guard);
 *  - GET document-types exposes `is_system`: true exactly for the coded types;
 *  - the application's own system documents keep working (clearance certificate, training approval, letters): covered
 *    by Clearance/ClearanceSpecTest, Training/TrainingSpecTest and the letters specs, which must stay green.
 * Tagged: fails today (a manual upload into a coded type is accepted; no `is_system`).
 */

use Database\Seeders\HrContentSeeder;
use Database\Seeders\LeaveSetupSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Modules\Documents\Models\DocumentType;
use Modules\Leave\Models\LeaveType;
use Modules\Requests\Models\RequestAttachment;
use Modules\Requests\Services\AttachmentStore;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

function sdPdf(): UploadedFile
{
    return UploadedFile::fake()->createWithContent('scan.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
}

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    Storage::fake('local');
    $this->travelTo('2026-11-23 10:00:00');
    $this->w = CoreWorld::build();
    $this->artisan('db:seed', ['--class' => HrContentSeeder::class, '--force' => true]);
    $this->coded = DB::table('document_types')->whereNotNull('code')->pluck('code', 'id')->all();
    expect($this->coded)->not->toBeEmpty('setup: no coded document type');
});

it('#14: a manual upload into ANY system (coded) document type → 422, no row and no file', function () {
    $fail = [];
    foreach ($this->coded as $typeId => $code) {
        $rows = DB::table('employee_documents')->count();
        $files = count(Storage::disk('local')->allFiles());
        app('auth')->forgetGuards();
        Sanctum::actingAs($this->w->hr->fresh());
        $r = test()->withHeaders(['Accept' => 'application/json'])->post("/api/v1/employees/{$this->w->employee->employee_id}/documents", ['document_type_id' => $typeId, 'title' => 'manual', 'file' => sdPdf()]);
        if ($r->status() !== 422) {
            $fail[] = "{$code}: {$r->status()}";
        }
        if (DB::table('employee_documents')->count() !== $rows || count(Storage::disk('local')->allFiles()) !== $files) {
            $fail[] = "{$code}: a row or a file was left";
        }
    }
    expect($fail)->toBe([], "#14:\n".implode("\n", $fail));
});

it('#14 guard: an ordinary (uncoded) document type still uploads', function () {
    $type = DocumentType::factory()->create(['code' => null, 'is_active' => true]);
    app('auth')->forgetGuards();
    Sanctum::actingAs($this->w->hr->fresh());
    expect(test()->withHeaders(['Accept' => 'application/json'])->post("/api/v1/employees/{$this->w->employee->employee_id}/documents", ['document_type_id' => $type->id, 'file' => sdPdf()])->status())->toBe(201);
});

it('#14: GET document-types exposes is_system, true exactly for the coded types', function () {
    DocumentType::factory()->create(['code' => null, 'is_active' => true]);
    app('auth')->forgetGuards();
    Sanctum::actingAs($this->w->hr->fresh());
    $rows = collect((array) test()->getJson('/api/v1/document-types?per_page=100')->assertOk()->json('data'));
    $fail = [];
    foreach ($rows as $row) {
        if (! array_key_exists('is_system', $row) || $row['is_system'] !== array_key_exists($row['id'], $this->coded)) {
            $fail[] = ($row['name_en'] ?? $row['id']).': is_system = '.json_encode($row['is_system'] ?? 'absent');
        }
    }
    expect($fail)->toBe([], "#14:\n".implode("\n", $fail));
});

it('#14 probes: an inactive coded type and an upper-case coded id are refused too', function () {
    [$typeId] = [array_key_first($this->coded)];
    app('auth')->forgetGuards();
    Sanctum::actingAs($this->w->hr->fresh());
    $upper = test()->withHeaders(['Accept' => 'application/json'])->post("/api/v1/employees/{$this->w->employee->employee_id}/documents", ['document_type_id' => strtoupper($typeId), 'file' => sdPdf()]);
    expect($upper->status())->toBe(422, '#14: an upper-case coded id slipped through');
    DB::table('document_types')->where('id', $typeId)->update(['is_active' => false]);
    $inactive = test()->withHeaders(['Accept' => 'application/json'])->post("/api/v1/employees/{$this->w->employee->employee_id}/documents", ['document_type_id' => $typeId, 'file' => sdPdf()]);
    expect($inactive->status())->toBe(422)->and(DB::table('employee_documents')->where('document_type_id', $typeId)->exists())->toBeFalse();
});

it('#14 bypass probe: a leave type cannot route its attachments into a system document type (copied on approval)', function () {
    $warning = (string) DB::table('document_types')->where('code', 'warning')->value('id');
    test()->seed(LeaveSetupSeeder::class);
    $type = LeaveType::query()->first();
    expect($type)->not->toBeNull('setup: no leave type');
    app('auth')->forgetGuards();
    Sanctum::actingAs($this->w->hr->fresh());
    DB::beginTransaction();
    try {
        $r = test()->patchJson("/api/v1/leave-types/{$type->id}", ['attachment_document_type_id' => $warning]);
        DB::commit();
    } catch (Throwable $e) {
        DB::rollBack();

        throw $e;
    }
    expect($r->status())->toBe(422, '#14 bypass: a leave type now copies employee attachments into the system type "warning" ('.$r->status().')')
        ->and(DB::table('leave_types')->where('id', $type->id)->value('attachment_document_type_id'))->not->toBe($warning);
});

it('L-DOC1 probes: creating a leave type with a system attachment type is refused; a legacy one never copies into it', function () {
    test()->seed(LeaveSetupSeeder::class);
    $warning = (string) DB::table('document_types')->where('code', 'warning')->value('id');
    app('auth')->forgetGuards();
    Sanctum::actingAs($this->w->hr->fresh());
    $create = test()->postJson('/api/v1/leave-types', ['code' => 'ldoc1', 'name_ar' => 'إجازة اختبار', 'name_en' => 'Probe leave', 'unit' => 'days', 'attachment_document_type_id' => $warning]);
    expect($create->status())->toBe(422, 'L-DOC1: a new leave type took a system attachment type ('.$create->status().')');

    // a type set to a coded type before the fix (database level): the copy target resolves to nothing
    $legacy = LeaveType::query()->firstOrFail();
    DB::table('leave_types')->where('id', $legacy->id)->update(['attachment_document_type_id' => $warning]);
    expect($legacy->fresh()->attachmentCopyTypeId())->toBeNull('L-DOC1: a legacy leave type still copies into a system type');

    // the shared copy service refuses a system type unless a fixed letters path asks for it
    $attachment = RequestAttachment::query()->first();
    if ($attachment !== null) {
        expect(fn () => app(AttachmentStore::class)->copyToEmployeeDocuments($attachment, $warning, null))
            ->toThrow(ValidationException::class);
    }
});
