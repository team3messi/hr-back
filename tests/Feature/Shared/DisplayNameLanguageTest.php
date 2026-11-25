<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Modules\Custody\Enums\CountStatus;
use Modules\Custody\Models\InventoryCount;

require_once dirname(__DIR__, 2).'/Security/Exports/ExportsSupport.php';

/*
| People are named in the request language (their employee record's translated name), never in Arabic only.
*/

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo('2026-11-23 10:00:00');
    $this->x = expWorld();
});

it('names the employee of a training in the request language', function () {
    $employee = $this->x->w->employee->fresh();
    $employee->employee->update(['full_name_ar' => 'سارة علي', 'full_name_en' => 'Sara Ali']);

    Sanctum::actingAs($employee);
    $id = $this->withHeaders(['Accept-Language' => 'en', 'Accept' => 'application/json'])->post('/api/v1/trainings', [
        'course_name' => 'Safety', 'provider' => 'Institute', 'starts_on' => '2026-10-01', 'ends_on' => '2026-10-02',
        'hours' => '8', 'certificate' => UploadedFile::fake()->createWithContent('c.pdf', "%PDF-1.4\n%%EOF\n"),
    ])->assertCreated()->assertJsonPath('data.employee.name', 'Sara Ali')->json('data.id');

    Sanctum::actingAs($this->x->w->hr->fresh());
    $this->withHeader('Accept-Language', 'ar')->getJson('/api/v1/trainings')->assertOk()->assertJsonPath('data.0.employee.name', 'سارة علي');
    expect($id)->toBeString();
});

it('names who signed an inventory count in the request language', function () {
    $signer = $this->x->w->itManager->fresh()->employee;
    $signer->update(['full_name_ar' => 'حيدر الزبيدي', 'full_name_en' => 'Haidar Al-Zubaidi']);
    $count = InventoryCount::factory()->create([
        'department_id' => $signer->department_id, 'status' => CountStatus::Submitted, 'counted_by_employee_id' => $signer->id,
        'submitted_at' => now(), 'signed_by_employee_id' => $signer->id, 'signed_at' => now(),
    ]);

    Sanctum::actingAs($this->x->w->hr->fresh());
    $this->withHeader('Accept-Language', 'en')->getJson("/api/v1/inventory-counts/{$count->id}")->assertOk()->assertJsonPath('data.signed_by.name', 'Haidar Al-Zubaidi');
    $this->withHeader('Accept-Language', 'ar')->getJson("/api/v1/inventory-counts/{$count->id}")->assertOk()->assertJsonPath('data.signed_by.name', 'حيدر الزبيدي');
});
