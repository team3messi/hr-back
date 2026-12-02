<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Employees\Models\Contract;
use Modules\Employees\Models\ContractPhoto;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;

require_once __DIR__.'/../Calendar/helpers.php';

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Storage::fake('local');
    $this->travelTo('2026-12-02 10:00:00');
});

/** @return array<string, mixed> */
function contractWithPhotos(Employee $employee, array $overrides = []): array
{
    return [
        'employee_id' => $employee->id,
        'type' => 'permanent',
        'starts_on' => '2026-12-01',
        'photos' => [UploadedFile::fake()->image('page-1.jpg'), UploadedFile::fake()->create('page-2.pdf', 20, 'application/pdf')],
        ...$overrides,
    ];
}

describe('POST contracts (with photos)', function () {
    it('creates the contract with its photos in order and lists them', function () {
        $employee = Employee::factory()->create();
        actingAsUser(userWithRoleList(Role::Hr));

        $this->post('/api/v1/contracts', contractWithPhotos($employee), ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.employee_id', $employee->id)
            ->assertJsonPath('data.photos.0.name', 'page-1.jpg')
            ->assertJsonPath('data.photos.1.name', 'page-2.pdf');

        $contract = Contract::query()->sole();
        expect($contract->photos()->count())->toBe(2);
        $contract->photos->each(fn (ContractPhoto $p) => Storage::disk('local')->assertExists($p->file_path));

        $this->getJson('/api/v1/contracts')->assertOk()->assertJsonCount(2, 'data.0.photos');
    });

    it('requires the employee, the type, the start date and at least one photo', function () {
        actingAsUser(userWithRoleList(Role::Hr));

        $this->postJson('/api/v1/contracts', [])->assertUnprocessable()
            ->assertJsonValidationErrors(['employee_id', 'type', 'starts_on', 'photos']);

        $this->post('/api/v1/contracts', contractWithPhotos(Employee::factory()->create(), ['photos' => []]), ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors(['photos']);

        expect(Contract::query()->count())->toBe(0);
    });

    it('refuses other file types and more than ten photos', function () {
        actingAsUser(userWithRoleList(Role::Hr));
        $employee = Employee::factory()->create();

        $this->post('/api/v1/contracts', contractWithPhotos($employee, ['photos' => [UploadedFile::fake()->create('x.exe', 5)]]), ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors(['photos.0']);
        $this->post('/api/v1/contracts', contractWithPhotos($employee, ['photos' => array_map(fn (int $i) => UploadedFile::fake()->image("p{$i}.jpg"), range(1, 11))]), ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors(['photos']);
    });

    it('stores nothing when the contract overlaps an existing one', function () {
        $employee = Employee::factory()->create();
        actingAsUser(userWithRoleList(Role::Hr));
        $this->post('/api/v1/contracts', contractWithPhotos($employee), ['Accept' => 'application/json'])->assertCreated();
        $files = count(Storage::disk('local')->allFiles());

        $this->post('/api/v1/contracts', contractWithPhotos($employee, ['starts_on' => '2027-01-01']), ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors(['starts_on']);

        expect(Contract::query()->count())->toBe(1)
            ->and(count(Storage::disk('local')->allFiles()))->toBe($files);
    });

    it('is only for contracts.manage, never one\'s own, and needs authentication', function () {
        $employee = Employee::factory()->create();
        $this->postJson('/api/v1/contracts', [])->assertUnauthorized();

        actingAsUser(userWithRoleList(Role::Employee));
        $this->post('/api/v1/contracts', contractWithPhotos($employee), ['Accept' => 'application/json'])->assertForbidden();

        $hr = userWithRoleList(Role::Hr);
        $own = Employee::factory()->create();
        $hr->employee()->associate($own)->save();
        userWithRoleList(Role::Hr); // another HR member exists, so no fallback
        actingAsUser($hr);
        $this->post('/api/v1/contracts', contractWithPhotos($own), ['Accept' => 'application/json'])->assertForbidden();
    });

    it('serves a photo through a signed link only to who may see the contract', function () {
        $employee = Employee::factory()->create();
        actingAsUser(userWithRoleList(Role::Hr));
        $this->post('/api/v1/contracts', contractWithPhotos($employee), ['Accept' => 'application/json'])->assertCreated();
        $contract = Contract::query()->sole();
        $photo = $contract->photos()->firstOrFail();

        $url = $this->getJson("/api/v1/contracts/{$contract->id}/photos/{$photo->id}")->assertOk()->json('data.url');
        $this->get($url)->assertOk();

        actingAsUser(userWithRoleList(Role::Employee));
        $this->getJson("/api/v1/contracts/{$contract->id}/photos/{$photo->id}")->assertNotFound();
    });
});
