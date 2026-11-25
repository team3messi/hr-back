<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Organization\Models\Department;

require_once __DIR__.'/Support/helpers.php';

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Storage::fake('local');
});

describe('POST employees/{id}/photo', function () {
    it('stores a JPG or PNG on the private disk and replaces the previous photo', function () {
        $employee = Employee::factory()->create();
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->post("/api/v1/employees/{$employee->id}/photo", ['photo' => UploadedFile::fake()->image('a.jpg')], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.has_photo', true);

        $first = $employee->fresh()?->photo_path;
        expect($first)->toStartWith("employees/{$employee->id}/photo/");
        Storage::disk('local')->assertExists((string) $first);

        $this->post("/api/v1/employees/{$employee->id}/photo", ['photo' => UploadedFile::fake()->image('b.png')], ['Accept' => 'application/json'])
            ->assertOk();

        $second = (string) $employee->fresh()?->photo_path;
        expect($second)->not->toBe($first)->toEndWith('.png');
        Storage::disk('local')->assertExists($second);
        Storage::disk('local')->assertMissing((string) $first);
    });

    it('rejects a file whose name does not match its content, and stores the content-detected extension', function () {
        $employee = Employee::factory()->create();
        Sanctum::actingAs(userWithRoles([Role::Hr]));
        $jpeg = UploadedFile::fake()->image('x.jpg')->getContent();

        $this->post("/api/v1/employees/{$employee->id}/photo", ['photo' => UploadedFile::fake()->createWithContent('evil.php', $jpeg)], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('photo');

        $this->post("/api/v1/employees/{$employee->id}/photo", ['photo' => UploadedFile::fake()->createWithContent('photo.JPEG', $jpeg)], ['Accept' => 'application/json'])
            ->assertOk();
        expect($employee->fresh()?->photo_path)->toEndWith('.jpg');
    });

    it('rejects other types, files over 2 MB and a missing file (P11)', function () {
        $employee = Employee::factory()->create();
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->post("/api/v1/employees/{$employee->id}/photo", ['photo' => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('photo');
        $this->post("/api/v1/employees/{$employee->id}/photo", ['photo' => UploadedFile::fake()->image('big.jpg')->size(2049)], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('photo');
        $this->postJson("/api/v1/employees/{$employee->id}/photo", [])->assertUnprocessable()->assertJsonValidationErrors('photo');
    });

    it('forbids every role without employees.manage', function (Role $role) {
        $employee = Employee::factory()->create();
        Sanctum::actingAs(userWithRoles([$role], withEmployee: ! in_array($role, [Role::SystemAdmin], true)));

        $this->post("/api/v1/employees/{$employee->id}/photo", ['photo' => UploadedFile::fake()->image('a.jpg')], ['Accept' => 'application/json'])
            ->assertStatus(a18Status($role));
    })->with(rolesExcept([Role::Hr]));

    it('requires authentication', function () {
        $employee = Employee::factory()->create();

        $this->postJson("/api/v1/employees/{$employee->id}/photo")->assertUnauthorized();
    });
});

describe('GET employees/{id}/photo', function () {
    beforeEach(function () {
        $this->travelTo('2026-11-19 10:00:00');
        $this->employee = Employee::factory()->create(['photo_path' => 'employees/x/photo/p.jpg']);
        Storage::disk('local')->put('employees/x/photo/p.jpg', 'JPEGDATA');
    });

    it('returns a 5-minute signed URL that streams the photo without a token', function () {
        Sanctum::actingAs(userWithRoles([Role::Ceo]));

        $response = $this->getJson("/api/v1/employees/{$this->employee->id}/photo")
            ->assertOk()
            ->assertJsonPath('data.expires_at', now()->addMinutes(5)->toIso8601String());

        $url = $response->json('data.url');
        expect($url)->toContain('/api/v1/files/employee-photos/'.$this->employee->id)->toContain('signature=');

        $this->app['auth']->forgetGuards();
        $download = $this->get($url)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        expect((string) $download->headers->get('Cache-Control'))->toContain('no-store'); // RC-02
        expect($download->streamedContent())->toBe('JPEGDATA');
    });

    it('rejects a tampered or expired signed URL', function () {
        Sanctum::actingAs(userWithRoles([Role::Hr]));
        $url = $this->getJson("/api/v1/employees/{$this->employee->id}/photo")->json('data.url');
        $other = Employee::factory()->create(['photo_path' => 'employees/x/photo/p.jpg']);

        $this->get(str_replace($this->employee->id, $other->id, $url))->assertForbidden();

        $this->travel(6)->minutes();
        $this->get($url)->assertForbidden();
    });

    it('gives the same access as the profile: self and department manager yes, others no', function () {
        $department = Department::factory()->create();
        $this->employee->update(['department_id' => $department->id]);
        $manager = Employee::factory()->inDepartment($department)->create();
        makeDepartmentManager($manager, $department);

        Sanctum::actingAs(userWithRoles(employee: $this->employee));
        $this->getJson("/api/v1/employees/{$this->employee->id}/photo")->assertOk();

        Sanctum::actingAs(userWithRoles(employee: $manager));
        $this->getJson("/api/v1/employees/{$this->employee->id}/photo")->assertOk();

        Sanctum::actingAs(userWithRoles([Role::Employee]));
        $this->getJson("/api/v1/employees/{$this->employee->id}/photo")->assertNotFound();
    });

    it('returns 404 when there is no photo', function () {
        $noPhoto = Employee::factory()->create();
        Sanctum::actingAs(userWithRoles([Role::Hr]));

        $this->getJson("/api/v1/employees/{$noPhoto->id}/photo")->assertNotFound();
    });

    it('requires authentication to get the URL', function () {
        $this->getJson("/api/v1/employees/{$this->employee->id}/photo")->assertUnauthorized();
        $this->getJson("/api/v1/files/employee-photos/{$this->employee->id}")->assertForbidden();
    });
});
