<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Modules\Documents\Models\DocumentType;
use Modules\Documents\Models\EmployeeDocument;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;

require_once __DIR__.'/../Calendar/helpers.php';

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Storage::fake('local');

    $this->parent = Department::factory()->create();
    $this->child = Department::factory()->childOf($this->parent)->create();
    $this->employee = Employee::factory()->inDepartment($this->child)->create();

    $this->visibleType = DocumentType::factory()->visibleToManager()->create();
    $this->hiddenType = DocumentType::factory()->create();
    $this->financialType = DocumentType::factory()->visibleToManager()->financial()->create();

    $this->visibleDoc = makeEmployeeDocument($this->employee, $this->visibleType);
    $this->hiddenDoc = makeEmployeeDocument($this->employee, $this->hiddenType);
    $this->financialDoc = makeEmployeeDocument($this->employee, $this->financialType);
});

function makeEmployeeDocument(Employee $employee, DocumentType $type): EmployeeDocument
{
    $path = "employee-documents/{$employee->id}/".fake()->uuid().'.pdf';
    Storage::disk('local')->put($path, '%PDF-1.4 test');

    return EmployeeDocument::factory()->create([
        'employee_id' => $employee->id,
        'document_type_id' => $type->id,
        'file_path' => $path,
        'original_name' => 'contract.pdf',
    ]);
}

function userForEmployee(Employee $employee): User
{
    return User::factory()->forEmployee($employee)->create()->assignRole(Role::Employee->value);
}

/** @return list<string> */
function documentIdsOf(TestResponse $response): array
{
    return collect($response->json('data'))->pluck('id')->sort()->values()->all();
}

/** @param  list<EmployeeDocument>  $documents @return list<string> */
function idsOfDocuments(array $documents): array
{
    return collect($documents)->pluck('id')->sort()->values()->all();
}

describe('GET employees/{id}/documents', function () {
    it('shows the employee all their own documents, financial included', function () {
        actingAsUser(userForEmployee($this->employee));

        $response = $this->getJson("/api/v1/employees/{$this->employee->id}/documents")->assertOk();

        expect(documentIdsOf($response))->toBe(idsOfDocuments([$this->visibleDoc, $this->hiddenDoc, $this->financialDoc]));
    });

    it('shows every document to documents.view_all', function (Role $role) {
        actingAsUser(userWithRoleList($role));

        $response = $this->getJson("/api/v1/employees/{$this->employee->id}/documents")
            ->assertOk()
            ->assertJsonPath('meta.total', 3)
            ->assertJsonStructure(['data' => [['id', 'employee_id', 'document_type_id', 'document_type' => ['id', 'name'], 'title', 'original_name', 'mime_type', 'size_bytes', 'expires_on', 'uploaded_by_user_id', 'created_at', 'deleted_at']]]);

        expect($response->json('data.0'))->not->toHaveKey('file_path');
    })->with([[Role::Hr]]);

    it('shows a department manager (whole subtree) only types visible to managers, never financial', function () {
        actingAsUser(managerUserOf($this->parent));

        $response = $this->getJson("/api/v1/employees/{$this->employee->id}/documents")->assertOk();

        expect(documentIdsOf($response))->toBe([$this->visibleDoc->id]);
    });

    it('refuses the manager of another department and of a sub-department for parent staff', function () {
        actingAsUser(managerUserOf(Department::factory()->create()));
        $this->getJson("/api/v1/employees/{$this->employee->id}/documents")->assertNotFound(); // A.18: another department

        $parentEmployee = Employee::factory()->inDepartment($this->parent)->create();
        actingAsUser(managerUserOf($this->child));
        $this->getJson("/api/v1/employees/{$parentEmployee->id}/documents")->assertNotFound(); // A.18: parent staff are hidden
    });

    it('refuses other roles and other employees', function (Role $role) {
        actingAsUser(userWithRoleList($role));

        $this->getJson("/api/v1/employees/{$this->employee->id}/documents")->assertStatus((in_array($role, [Role::Employee, Role::SystemAdmin, Role::Storekeeper], true) ? 404 : 403) /* A.18: those roles cannot see another employee */);
    })->with(plainRoles());

    it('filters by document type', function () {
        actingAsUser(userWithRoleList(Role::Hr));

        $response = $this->getJson("/api/v1/employees/{$this->employee->id}/documents?document_type_id={$this->hiddenType->id}");

        expect(documentIdsOf($response))->toBe([$this->hiddenDoc->id]);
    });

    it('lets documents.manage list deleted documents with the trashed filter', function () {
        $this->hiddenDoc->delete();
        actingAsUser(userWithRoleList(Role::Hr));

        expect(documentIdsOf($this->getJson("/api/v1/employees/{$this->employee->id}/documents")))
            ->toBe(idsOfDocuments([$this->visibleDoc, $this->financialDoc]))
            ->and(documentIdsOf($this->getJson("/api/v1/employees/{$this->employee->id}/documents?trashed=only")))
            ->toBe([$this->hiddenDoc->id])
            ->and(documentIdsOf($this->getJson("/api/v1/employees/{$this->employee->id}/documents?trashed=with")))
            ->toHaveCount(3);

        $this->getJson("/api/v1/employees/{$this->employee->id}/documents?trashed=only")->assertJsonPath('data.0.deleted_at', fn ($value) => is_string($value));
    });

    it('refuses the trashed filter without documents.manage', function () {
        actingAsUser(managerUserOf($this->employee->department)); // may list, may not see deleted documents
        $this->getJson("/api/v1/employees/{$this->employee->id}/documents?trashed=only")->assertForbidden();

        actingAsUser(userForEmployee($this->employee));
        $this->getJson("/api/v1/employees/{$this->employee->id}/documents?trashed=with")->assertForbidden();
    });

    it('validates filters', function () {
        actingAsUser(userWithRoleList(Role::Hr));

        $this->getJson("/api/v1/employees/{$this->employee->id}/documents?trashed=all&per_page=0")
            ->assertUnprocessable()->assertJsonValidationErrors(['trashed', 'per_page']);
    });

    it('requires authentication', function () {
        $this->getJson("/api/v1/employees/{$this->employee->id}/documents")->assertUnauthorized();
    });
});

describe('POST employees/{id}/documents', function () {
    it('uploads a document to the private disk under the employee folder', function () {
        $hr = actingAsUser(userWithRoleList(Role::Hr));

        $response = $this->post("/api/v1/employees/{$this->employee->id}/documents", [
            'document_type_id' => $this->visibleType->id,
            'title' => 'Degree',
            'file' => UploadedFile::fake()->create('degree.pdf', 500, 'application/pdf'),
        ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.title', 'Degree')
            ->assertJsonPath('data.original_name', 'degree.pdf')
            ->assertJsonPath('data.mime_type', 'application/pdf')
            ->assertJsonPath('data.document_type.id', $this->visibleType->id)
            ->assertJsonPath('data.uploaded_by_user_id', $hr->id);

        $document = EmployeeDocument::query()->findOrFail($response->json('data.id'));

        expect($document->file_path)->toStartWith("employee-documents/{$this->employee->id}/")
            ->and($document->size_bytes)->toBe(500 * 1024);
        Storage::disk('local')->assertExists($document->file_path);
    });

    it('accepts JPG and PNG files and a 10 MB file', function (string $name, string $mime, int $kb) {
        actingAsUser(userWithRoleList(Role::Hr));

        $this->post("/api/v1/employees/{$this->employee->id}/documents", [
            'document_type_id' => $this->visibleType->id,
            'file' => UploadedFile::fake()->create($name, $kb, $mime),
        ], ['Accept' => 'application/json'])->assertCreated();
    })->with([
        'jpg' => ['photo.jpg', 'image/jpeg', 100],
        'png' => ['scan.png', 'image/png', 100],
        'exactly 10 MB' => ['big.pdf', 'application/pdf', 10_240],
    ]);

    it('stores the file with the extension detected from its content, not the client name', function () {
        actingAsUser(userWithRoleList(Role::Hr));

        $id = $this->post("/api/v1/employees/{$this->employee->id}/documents", [
            'document_type_id' => $this->visibleType->id,
            'file' => UploadedFile::fake()->create('x.html', 10, 'image/png'),
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.original_name', 'x.html')->json('data.id');

        $path = EmployeeDocument::query()->findOrFail($id)->file_path;

        expect($path)->toEndWith('.png')->not->toContain('.html');
        Storage::disk('local')->assertExists($path);
    });

    it('accepts an expiry date only for types with an expiry', function () {
        $expiring = DocumentType::factory()->withExpiry()->create();
        actingAsUser(userWithRoleList(Role::Hr));

        $this->post("/api/v1/employees/{$this->employee->id}/documents", [
            'document_type_id' => $expiring->id,
            'expires_on' => '2030-01-31',
            'file' => UploadedFile::fake()->create('id.pdf', 100, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.expires_on', '2030-01-31');

        $this->post("/api/v1/employees/{$this->employee->id}/documents", [
            'document_type_id' => $this->visibleType->id,
            'expires_on' => '2030-01-31',
            'file' => UploadedFile::fake()->create('cv.pdf', 100, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('expires_on');
    });

    it('validates the upload', function (Closure $payload, string $error) {
        actingAsUser(userWithRoleList(Role::Hr));
        $inactive = DocumentType::factory()->create(['is_active' => false]);

        $this->post("/api/v1/employees/{$this->employee->id}/documents", [
            'document_type_id' => $this->visibleType->id,
            'file' => UploadedFile::fake()->create('a.pdf', 100, 'application/pdf'),
            ...$payload($inactive),
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors($error);
    })->with([
        'missing file' => [fn () => ['file' => null], 'file'],
        'wrong file type' => [fn () => ['file' => UploadedFile::fake()->create('notes.txt', 10, 'text/plain')], 'file'],
        'over 10 MB' => [fn () => ['file' => UploadedFile::fake()->create('big.pdf', 10_241, 'application/pdf')], 'file'],
        'missing type' => [fn () => ['document_type_id' => null], 'document_type_id'],
        'unknown type' => [fn () => ['document_type_id' => '0195f3b0-0000-7000-8000-000000000000'], 'document_type_id'],
        'inactive type' => [fn (DocumentType $inactive) => ['document_type_id' => $inactive->id], 'document_type_id'],
        'bad expiry date' => [fn () => ['expires_on' => '31/01/2030'], 'expires_on'],
    ]);

    it('stores nothing when validation fails', function () {
        actingAsUser(userWithRoleList(Role::Hr));

        $this->post("/api/v1/employees/{$this->employee->id}/documents", [
            'document_type_id' => $this->visibleType->id,
            'expires_on' => '2030-01-31',
            'file' => UploadedFile::fake()->create('cv.pdf', 100, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertUnprocessable();

        expect(EmployeeDocument::query()->count())->toBe(3)
            ->and(Storage::disk('local')->allFiles("employee-documents/{$this->employee->id}"))->toHaveCount(3);
    });

    it('allows uploading for a terminated employee', function () {
        $terminated = Employee::factory()->terminated()->create();
        actingAsUser(userWithRoleList(Role::Hr));

        $this->post("/api/v1/employees/{$terminated->id}/documents", [
            'document_type_id' => $this->visibleType->id,
            'file' => UploadedFile::fake()->create('a.pdf', 100, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertCreated();
    });

    it('is forbidden without documents.manage', function (Role $role) {
        actingAsUser(userWithRoleList($role));

        $this->post("/api/v1/employees/{$this->employee->id}/documents", [
            'document_type_id' => $this->visibleType->id,
            'file' => UploadedFile::fake()->create('a.pdf', 100, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertStatus((in_array($role, [Role::Employee, Role::SystemAdmin, Role::Storekeeper], true) ? 404 : 403) /* A.18: those roles cannot see another employee */);
    })->with([...plainRoles()]);

    it('is forbidden for the employee and their manager', function () {
        $payload = fn () => ['document_type_id' => $this->visibleType->id, 'file' => UploadedFile::fake()->create('a.pdf', 100, 'application/pdf')];

        actingAsUser(userForEmployee($this->employee));
        $this->post("/api/v1/employees/{$this->employee->id}/documents", $payload(), ['Accept' => 'application/json'])->assertForbidden();

        actingAsUser(managerUserOf($this->parent));
        $this->post("/api/v1/employees/{$this->employee->id}/documents", $payload(), ['Accept' => 'application/json'])->assertForbidden();
    });

    it('requires authentication', function () {
        $this->postJson("/api/v1/employees/{$this->employee->id}/documents", [])->assertUnauthorized();
    });
});

describe('GET documents/{id}/download', function () {
    it('returns a signed URL valid for 5 minutes in a data wrapper', function () {
        $this->travelTo('2026-11-19 10:00:00');
        actingAsUser(userWithRoleList(Role::Hr));

        $response = $this->getJson("/api/v1/documents/{$this->visibleDoc->id}/download")
            ->assertOk()
            ->assertJsonStructure(['data' => ['url', 'expires_at']]);

        expect(array_keys($response->json('data')))->toBe(['url', 'expires_at'])
            ->and($response->json('data.expires_at'))->toBe('2026-11-19T10:05:00+03:00')
            ->and($response->json('data.url'))->toContain("/api/v1/documents/{$this->visibleDoc->id}/file")
            ->toContain('signature=');
    });

    it('follows the list visibility rules', function () {
        actingAsUser(userForEmployee($this->employee));
        $this->getJson("/api/v1/documents/{$this->financialDoc->id}/download")->assertOk();

        actingAsUser(userWithRoleList(Role::Hr));
        $this->getJson("/api/v1/documents/{$this->hiddenDoc->id}/download")->assertOk();

        actingAsUser(managerUserOf($this->parent));
        $this->getJson("/api/v1/documents/{$this->visibleDoc->id}/download")->assertOk();
        $this->getJson("/api/v1/documents/{$this->hiddenDoc->id}/download")->assertNotFound();
        $this->getJson("/api/v1/documents/{$this->financialDoc->id}/download")->assertNotFound();

        actingAsUser(managerUserOf(Department::factory()->create()));
        $this->getJson("/api/v1/documents/{$this->visibleDoc->id}/download")->assertNotFound();
    });

    it('refuses other roles', function (Role $role) {
        actingAsUser(userWithRoleList($role));

        $this->getJson("/api/v1/documents/{$this->visibleDoc->id}/download")->assertNotFound();
    })->with(plainRoles());

    it('returns 404 for a deleted document', function () {
        $this->visibleDoc->delete();
        actingAsUser(userWithRoleList(Role::Hr));

        $this->getJson("/api/v1/documents/{$this->visibleDoc->id}/download")->assertNotFound();
    });

    it('refuses (403, not 500) a document whose employee is soft-deleted', function (string $who) {
        $this->employee->delete();
        actingAsUser($who === 'hr' ? userWithRoleList(Role::Hr) : managerUserOf($this->parent));

        $this->getJson("/api/v1/documents/{$this->visibleDoc->id}/download")->assertNotFound();
    })->with(['hr', 'manager']);

    it('requires authentication', function () {
        $this->getJson("/api/v1/documents/{$this->visibleDoc->id}/download")->assertUnauthorized();
    });
});

describe('GET documents/{id}/file (signed)', function () {
    it('streams the file without auth and audits the download against the requester', function () {
        $manager = actingAsUser(managerUserOf($this->parent));
        $url = $this->getJson("/api/v1/documents/{$this->visibleDoc->id}/download")->json('data.url');
        $this->app['auth']->forgetGuards();

        $response = $this->get($url)->assertOk();

        expect($response->streamedContent())->toBe('%PDF-1.4 test')
            ->and($response->headers->get('content-disposition'))->toContain('contract.pdf')
            ->and($response->headers->get('x-content-type-options'))->toBe('nosniff')
            ->and((string) $response->headers->get('cache-control'))->toContain('no-store'); // RC-02

        $entry = AuditLog::query()->where('action', AuditAction::DocumentDownloaded)->sole();
        expect($entry->subject_id)->toBe($this->visibleDoc->id)
            ->and($entry->actor_user_id)->toBe($manager->id);
    });

    it('rejects an expired URL', function () {
        actingAsUser(userWithRoleList(Role::Hr));
        $url = $this->getJson("/api/v1/documents/{$this->visibleDoc->id}/download")->json('data.url');

        $this->travel(6)->minutes();

        $this->get($url)->assertForbidden();
        expect(AuditLog::query()->where('action', AuditAction::DocumentDownloaded)->count())->toBe(0);
    });

    it('rejects a tampered or missing signature', function () {
        actingAsUser(userWithRoleList(Role::Hr));
        $url = $this->getJson("/api/v1/documents/{$this->visibleDoc->id}/download")->json('data.url');

        $this->get(str_replace($this->visibleDoc->id, $this->financialDoc->id, $url))->assertForbidden();
        $this->get(preg_replace('/signature=[^&]+/', 'signature=forged', $url))->assertForbidden();
        $this->get("/api/v1/documents/{$this->visibleDoc->id}/file")->assertForbidden();
        expect(AuditLog::query()->where('action', AuditAction::DocumentDownloaded)->count())->toBe(0);
    });

    it('returns 404 once the document has been deleted', function () {
        actingAsUser(userWithRoleList(Role::Hr));
        $url = $this->getJson("/api/v1/documents/{$this->visibleDoc->id}/download")->json('data.url');
        $this->visibleDoc->delete();

        $this->get($url)->assertNotFound();
    });
});

describe('DELETE documents/{id} and POST documents/{id}/restore', function () {
    it('soft-deletes and restores a document, keeping the file', function () {
        actingAsUser(userWithRoleList(Role::Hr));

        $this->deleteJson("/api/v1/documents/{$this->visibleDoc->id}")->assertNoContent();

        expect(EmployeeDocument::query()->find($this->visibleDoc->id))->toBeNull()
            ->and(EmployeeDocument::withTrashed()->find($this->visibleDoc->id))->not->toBeNull()
            ->and(AuditLog::query()->where('subject_id', $this->visibleDoc->id)->where('action', AuditAction::Deleted)->exists())->toBeTrue();
        Storage::disk('local')->assertExists($this->visibleDoc->file_path);

        $this->postJson("/api/v1/documents/{$this->visibleDoc->id}/restore")
            ->assertOk()
            ->assertJsonPath('data.id', $this->visibleDoc->id)
            ->assertJsonPath('data.deleted_at', null);

        expect(EmployeeDocument::query()->find($this->visibleDoc->id))->not->toBeNull()
            ->and(AuditLog::query()->where('subject_id', $this->visibleDoc->id)->where('action', AuditAction::Restored)->exists())->toBeTrue();
    });

    it('refuses delete and restore without documents.manage', function (Role $role) {
        $deleted = makeEmployeeDocument($this->employee, $this->visibleType);
        $deleted->delete();
        actingAsUser(userWithRoleList($role));

        $this->deleteJson("/api/v1/documents/{$this->visibleDoc->id}")->assertForbidden();
        $this->postJson("/api/v1/documents/{$deleted->id}/restore")->assertForbidden();
    })->with([...plainRoles()]);

    it('refuses delete and restore for the employee and their manager', function () {
        foreach ([userForEmployee($this->employee), managerUserOf($this->parent)] as $user) {
            actingAsUser($user);

            $this->deleteJson("/api/v1/documents/{$this->visibleDoc->id}")->assertForbidden();
            $this->postJson("/api/v1/documents/{$this->visibleDoc->id}/restore")->assertForbidden();
        }
    });

    it('requires authentication', function () {
        $this->deleteJson("/api/v1/documents/{$this->visibleDoc->id}")->assertUnauthorized();
        $this->postJson("/api/v1/documents/{$this->visibleDoc->id}/restore")->assertUnauthorized();
    });
});

describe('document signed links re-check access at download', function () {
    it('refuses a valid signed URL once the signer was disabled', function () {
        $hr = userWithRoleList(Role::Hr);
        actingAsUser($hr);
        $url = $this->getJson("/api/v1/documents/{$this->visibleDoc->id}/download")->assertOk()->json('data.url');
        $this->get($url)->assertOk();

        $hr->forceFill(['is_active' => false])->save();
        $this->get($url)->assertNotFound();
    });

    it('answers a bad signature alike for a real and an unknown id', function () {
        $this->get("/api/v1/documents/{$this->visibleDoc->id}/file?signature=bad")->assertForbidden();
        $this->get('/api/v1/documents/'.fake()->uuid().'/file?signature=bad')->assertForbidden();
        $this->get("/api/v1/files/contracts/{$this->visibleDoc->id}?signature=bad")->assertForbidden();
        $this->get('/api/v1/files/employee-photos/'.$this->employee->id.'?signature=bad')->assertForbidden();
        $this->get('/api/v1/files/employee-photos/'.fake()->uuid().'?signature=bad')->assertForbidden();
    });
});
