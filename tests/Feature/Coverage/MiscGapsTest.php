<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Modules\Complaints\Actions\CreateComplaintDelegation;
use Modules\Complaints\Enums\ComplaintChannel;
use Modules\DepartmentReports\Actions\OpenPerformanceCycle;
use Modules\Documents\Models\EmployeeDocument;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\RefreshToken;
use Modules\Identity\Models\User;
use Modules\Performance\Models\EmployeeEvaluation;
use Modules\Store\Models\Handover;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

require_once __DIR__.'/../Employees/Support/helpers.php';
require_once __DIR__.'/../DepartmentReports/DepartmentReportsHelpers.php';

/*
| Coverage part 2: the remaining 422 cases and the RefreshToken prunable query.
*/

it('prunes only refresh tokens unused for the inactivity window (RefreshToken::prunable)', function () {
    $this->travelTo('2026-11-24 10:00:00');
    $this->seed(RolesAndPermissionsSeeder::class);
    $user = User::factory()->create();
    $make = fn (string $created, ?string $lastUsed) => RefreshToken::query()->forceCreate([
        'user_id' => $user->id, 'family_id' => (string) Str::uuid7(), 'token_hash' => hash('sha256', Str::random(40)),
        'created_at' => $created, 'updated_at' => $created, 'last_used_at' => $lastUsed,
    ]);

    $staleNeverUsed = $make('2026-10-24 09:00:00', null);           // created 31 days ago, never used
    $staleUsed = $make('2026-09-01 10:00:00', '2026-10-24 09:59:00'); // last used just over 30 days ago
    $recentlyUsed = $make('2026-09-01 10:00:00', '2026-11-01 10:00:00');
    $fresh = $make('2026-11-20 10:00:00', null);
    $edge = $make('2026-10-25 10:00:00', null);                       // exactly 30 days: kept

    expect((new RefreshToken)->prunable()->pluck('id')->sort()->values()->all())
        ->toBe(collect([$staleNeverUsed->id, $staleUsed->id])->sort()->values()->all());

    $this->artisan('model:prune', ['--model' => [RefreshToken::class]])->assertSuccessful();
    expect(RefreshToken::query()->pluck('id')->sort()->values()->all())
        ->toBe(collect([$recentlyUsed->id, $fresh->id, $edge->id])->sort()->values()->all());
});

it('validates the handover scan upload', function () {
    Storage::fake('local');
    $this->seed(RolesAndPermissionsSeeder::class);
    $handover = Handover::factory()->create();
    Sanctum::actingAs(userWithRoles([Role::Storekeeper]));

    $url = "/api/v1/handovers/{$handover->id}/attachments";
    $this->post($url, [], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('file');
    $this->post($url, ['file' => UploadedFile::fake()->create('scan.exe', 10)], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors('file');
    $this->post($url, ['file' => UploadedFile::fake()->create('scan.pdf', 11 * 1024, 'application/pdf')], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors('file');

    Sanctum::actingAs(userWithRoles()); // A.18: an unrelated user may not see the handover at all → 404
    $this->post($url, ['file' => UploadedFile::fake()->create('scan.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])->assertNotFound();
});

it('restoring a document that is not deleted changes nothing; only documents.manage may restore', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $document = EmployeeDocument::factory()->create();

    Sanctum::actingAs(userWithRoles());
    $this->postJson("/api/v1/documents/{$document->id}/restore")->assertForbidden();

    Sanctum::actingAs(userWithRoles([Role::Hr]));
    $this->postJson("/api/v1/documents/{$document->id}/restore")->assertOk();
    expect($document->fresh()?->trashed())->toBeFalse();

    $document->delete();
    $this->postJson("/api/v1/documents/{$document->id}/restore")->assertOk();
    expect($document->fresh()?->trashed())->toBeFalse();
});

it('validates reassigning an evaluator', function () {
    $s = drSetup();
    $this->travelTo('2026-12-01 00:30:00');
    app(OpenPerformanceCycle::class)->handle(CarbonImmutable::now());
    $evaluation = EmployeeEvaluation::query()->where('employee_id', $s['employee']->id)->sole();
    $url = "/api/v1/evaluations/{$evaluation->id}/reassign";
    $left = Employee::factory()->create(['status' => EmployeeStatus::Terminated, 'terminated_at' => '2026-11-15']);

    Sanctum::actingAs($s['admin']);
    $this->postJson($url, [])->assertUnprocessable()->assertJsonValidationErrors('evaluator_employee_id');
    $this->postJson($url, ['evaluator_employee_id' => 'nope'])->assertUnprocessable()->assertJsonValidationErrors('evaluator_employee_id');
    $this->postJson($url, ['evaluator_employee_id' => '01a1f3cc-0000-7000-8000-000000000000'])->assertUnprocessable()->assertJsonValidationErrors('evaluator_employee_id');
    $this->postJson($url, ['evaluator_employee_id' => $s['employee']->id])->assertUnprocessable()->assertJsonValidationErrors('evaluator_employee_id'); // themselves
    $this->postJson($url, ['evaluator_employee_id' => $left->id])->assertUnprocessable()->assertJsonValidationErrors('evaluator_employee_id');  // inactive
    expect($evaluation->fresh()?->evaluator_employee_id)->toBe($s['manager']->id);
});

it('refuses to revoke a complaint delegation twice (422)', function () {
    $w = CoreWorld::build();
    $delegation = app(CreateComplaintDelegation::class)->handle($w->ceo, ComplaintChannel::Ceo, $w->gmManager, now(), now()->addDays(2));

    Sanctum::actingAs($w->ceo);
    $this->postJson("/api/v1/complaint-delegations/{$delegation->id}/revoke")->assertOk();
    $this->postJson("/api/v1/complaint-delegations/{$delegation->id}/revoke")->assertUnprocessable()->assertJsonValidationErrors('delegation');
});
