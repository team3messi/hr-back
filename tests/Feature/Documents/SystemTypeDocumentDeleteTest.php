<?php

declare(strict_types=1);

/*
| Worker 4 (L-CL1): a document of a system type (a document type with a code) is an archived record: nobody deletes it,
| not even HR; ordinary documents stay deletable.
*/

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Documents\Models\DocumentType;
use Modules\Documents\Models\EmployeeDocument;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->hr = tap(User::factory()->forEmployee()->create())->assignRole(['employee', 'hr']);
    $this->employee = Employee::factory()->create();
});

it('refuses to delete a document of any coded type (422), for HR too; the document stays', function (string $code) {
    $type = DocumentType::query()->where('code', $code)->first() ?? DocumentType::factory()->create(['code' => $code]);
    $document = EmployeeDocument::factory()->create(['employee_id' => $this->employee->id, 'document_type_id' => $type->id]);

    Sanctum::actingAs($this->hr);
    $this->deleteJson("/api/v1/documents/{$document->id}")
        ->assertUnprocessable()
        ->assertJsonPath('errors.document.0', __('documents.system_type_locked'));

    expect(DB::table('employee_documents')->where('id', $document->id)->value('deleted_at'))->toBeNull();
})->with(['thank_you_letter', 'warning', 'contract_letter', 'clearance_certificate', 'some_future_system_type']);

it('still deletes an ordinary (uncoded) document', function () {
    $document = EmployeeDocument::factory()->create(['employee_id' => $this->employee->id, 'document_type_id' => DocumentType::factory()->create()->id]);

    Sanctum::actingAs($this->hr);
    $this->deleteJson("/api/v1/documents/{$document->id}")->assertNoContent();

    expect(EmployeeDocument::query()->withTrashed()->find($document->id)?->trashed())->toBeTrue();
});

it('the refusal message exists in Arabic and English', function () {
    expect(__('documents.system_type_locked', [], 'ar'))->not->toBe('documents.system_type_locked')
        ->and(__('documents.system_type_locked', [], 'en'))->not->toBe('documents.system_type_locked');
});
