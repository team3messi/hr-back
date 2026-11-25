<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Documents\Models\DocumentType;
use Modules\Documents\Models\EmployeeDocument;
use Modules\Identity\Enums\Role;
use Modules\Organization\Models\Department;
use Modules\Requests\Models\FaultReport;
use Modules\Requests\Models\RequestAttachment;
use Modules\Requests\Services\AttachmentStore;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;

require_once __DIR__.'/../Calendar/helpers.php';

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Storage::fake('local');

    $this->department = Department::factory()->create();
    $this->reporter = userWithRoleList();
    $this->reporter->employee->update(['department_id' => $this->department->id]);
    $this->report = FaultReport::factory()->forReporter($this->reporter->employee()->firstOrFail())->create();
    $this->store = app(AttachmentStore::class);
});

function attachToFaultReport(FaultReport $report, bool $restricted = false): RequestAttachment
{
    return app(AttachmentStore::class)->store($report, UploadedFile::fake()->create('scan.pdf', 20, 'application/pdf'), null, $restricted);
}

describe('AttachmentStore::store', function () {
    it('stores the file privately with the content-detected extension and records it', function () {
        $attachment = $this->store->store($this->report, UploadedFile::fake()->create('evil.html', 10, 'image/png'), $this->reporter, restricted: true);

        expect($attachment->attachable_id)->toBe($this->report->id)
            ->and($attachment->attachable_type)->toBe($this->report->getMorphClass())
            ->and($attachment->file_path)->toStartWith("request-attachments/{$this->report->id}/")->toEndWith('.png')
            ->and($attachment->original_name)->toBe('evil.html')
            ->and($attachment->mime_type)->toBe('image/png')
            ->and($attachment->restricted)->toBeTrue()
            ->and($attachment->uploaded_by_user_id)->toBe($this->reporter->id);
        Storage::disk('local')->assertExists($attachment->file_path);
    });

    it('refuses an unsupported file type', function () {
        $this->store->store($this->report, UploadedFile::fake()->create('notes.txt', 1, 'text/plain'), null);
    })->throws(RuntimeException::class);

    it('deletes the stored file when the record cannot be written', function () {
        $unsaved = FaultReport::factory()->make(); // no id: the insert fails

        expect(fn () => $this->store->store($unsaved, UploadedFile::fake()->create('a.pdf', 5, 'application/pdf'), null))->toThrow(QueryException::class)
            ->and(Storage::disk('local')->allFiles())->toBe([]);
    });

    it('provides validation rules for PDF/JPG/PNG up to 10 MB', function () {
        expect(AttachmentStore::rules())->toBe(['file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'])
            ->and(AttachmentStore::rules(AttachmentStore::IMAGE_MIMES))->toBe(['file', 'mimes:jpg,jpeg,png', 'max:10240']);
    });
});

describe('GET attachments/{id}/download', function () {
    it('returns a 5-minute signed link to whoever may see the request', function (string $who) {
        $this->travelTo('2026-11-19 10:00:00');
        $attachment = attachToFaultReport($this->report);
        actingAsUser(match ($who) {
            'reporter' => $this->reporter,
            'manager' => managerUserOf($this->department),
            'hr' => userWithRoleList(Role::Hr),
        });

        $response = $this->getJson("/api/v1/attachments/{$attachment->id}/download")->assertOk();

        expect(array_keys($response->json('data')))->toBe(['url', 'expires_at'])
            ->and($response->json('data.expires_at'))->toBe('2026-11-19T10:05:00+03:00')
            ->and($response->json('data.url'))->toContain("/api/v1/attachments/{$attachment->id}/file")->toContain('signature=');
    })->with(['reporter', 'manager', 'hr']);

    it('refuses users who cannot see the request', function (string $who) {
        $attachment = attachToFaultReport($this->report);
        actingAsUser(match ($who) {
            'colleague' => userWithRoleList(),
            'other manager' => managerUserOf(Department::factory()->create()),
        });

        $this->getJson("/api/v1/attachments/{$attachment->id}/download")->assertNotFound();
    })->with(['colleague', 'other manager']);

    it('opens a restricted attachment only for the requester and HR, never for managers', function () {
        $attachment = attachToFaultReport($this->report, restricted: true);
        $url = "/api/v1/attachments/{$attachment->id}/download";

        foreach ([$this->reporter, userWithRoleList(Role::Hr)] as $allowed) {
            actingAsUser($allowed);
            $this->getJson($url)->assertOk();
        }

        foreach ([managerUserOf($this->department), userWithRoleList()] as $refused) {
            actingAsUser($refused);
            $this->getJson($url)->assertNotFound(); // Forbidden answers like unknown
        }
    });

    it('returns 404 for a deleted attachment', function () {
        $attachment = attachToFaultReport($this->report);
        $attachment->delete();
        actingAsUser($this->reporter);

        $this->getJson("/api/v1/attachments/{$attachment->id}/download")->assertNotFound();
    });

    it('requires authentication', function () {
        $this->getJson('/api/v1/attachments/'.attachToFaultReport($this->report)->id.'/download')->assertUnauthorized();
    });
});

describe('GET attachments/{id}/file (signed)', function () {
    it('streams the file with nosniff and audits the download against the requester', function () {
        $attachment = attachToFaultReport($this->report, restricted: true);
        actingAsUser($this->reporter);
        $url = $this->getJson("/api/v1/attachments/{$attachment->id}/download")->json('data.url');
        app('auth')->forgetGuards();

        $response = $this->get($url)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');

        $entry = AuditLog::query()->where('action', AuditAction::DocumentDownloaded)->sole();
        expect($response->headers->get('Content-Disposition'))->toContain('scan.pdf')
            ->and($entry->actor_user_id)->toBe($this->reporter->id)
            ->and($entry->subject_id)->toBe($attachment->id)
            ->and($entry->meta)->toMatchArray(['attachable_id' => $this->report->id, 'restricted' => true]);
    });

    it('refuses a tampered or expired signature', function () {
        $this->travelTo('2026-11-19 10:00:00');
        $attachment = attachToFaultReport($this->report);
        actingAsUser($this->reporter);
        $url = $this->getJson("/api/v1/attachments/{$attachment->id}/download")->json('data.url');

        $this->get($url.'x')->assertForbidden();
        $this->travelTo('2026-11-19 10:06:00');
        $this->get($url)->assertForbidden();
    });

    it('returns 404 when the file is missing', function () {
        $attachment = attachToFaultReport($this->report);
        Storage::disk('local')->delete($attachment->file_path);
        actingAsUser($this->reporter);

        $this->get($this->getJson("/api/v1/attachments/{$attachment->id}/download")->json('data.url'))->assertNotFound();
    });
});

describe('AttachmentStore::copyToEmployeeDocuments (D5)', function () {
    it('copies the file into the requester documents with the given type, once', function () {
        $type = DocumentType::factory()->create();
        $attachment = attachToFaultReport($this->report);
        $hr = userWithRoleList(Role::Hr);

        $document = $this->store->copyToEmployeeDocuments($attachment, $type->id, $hr->id);

        expect($document->employee_id)->toBe($this->reporter->employee_id)
            ->and($document->document_type_id)->toBe($type->id)
            ->and($document->original_name)->toBe('scan.pdf')
            ->and($document->mime_type)->toBe('application/pdf')
            ->and($document->uploaded_by_user_id)->toBe($hr->id)
            ->and($document->file_path)->toStartWith("employee-documents/{$this->reporter->employee_id}/")->toEndWith('.pdf')
            ->and($document->file_path)->not->toBe($attachment->file_path)
            ->and(Storage::disk('local')->get($document->file_path))->toBe(Storage::disk('local')->get($attachment->file_path))
            ->and($attachment->refresh()->employee_document_id)->toBe($document->id);

        $again = $this->store->copyToEmployeeDocuments($attachment, $type->id, $hr->id);

        expect($again->id)->toBe($document->id)
            ->and(EmployeeDocument::query()->count())->toBe(1)
            ->and(Storage::disk('local')->allFiles("employee-documents/{$this->reporter->employee_id}"))->toHaveCount(1);
    });

    it('refuses to copy a restricted (medical) file into a manager-visible document type, but allows a hidden one', function () {
        $attachment = attachToFaultReport($this->report, restricted: true);

        expect(fn () => $this->store->copyToEmployeeDocuments($attachment, DocumentType::factory()->visibleToManager()->create()->id, null))
            ->toThrow(ValidationException::class)
            ->and(EmployeeDocument::query()->count())->toBe(0)
            ->and(Storage::disk('local')->allFiles("employee-documents/{$this->reporter->employee_id}"))->toBe([]);

        $document = $this->store->copyToEmployeeDocuments($attachment, DocumentType::factory()->create()->id, null);

        expect($document->exists)->toBeTrue();
    });

    it('returns the document of a copy made concurrently and drops its own file (idempotent under the lock)', function () {
        $type = DocumentType::factory()->create();
        $attachment = attachToFaultReport($this->report);
        $stale = RequestAttachment::query()->findOrFail($attachment->id); // loaded before the other copy
        $first = $this->store->copyToEmployeeDocuments($attachment, $type->id, null);

        $second = $this->store->copyToEmployeeDocuments($stale, $type->id, null);

        expect($second->id)->toBe($first->id)
            ->and(EmployeeDocument::query()->count())->toBe(1)
            ->and(Storage::disk('local')->allFiles("employee-documents/{$this->reporter->employee_id}"))->toBe([$first->file_path]);
    });

    it('removes the copied file when the document cannot be created', function () {
        $attachment = attachToFaultReport($this->report);

        $type = DocumentType::factory()->create();
        EmployeeDocument::creating(fn () => throw new RuntimeException('insert failed')); // the document insert fails

        expect(fn () => $this->store->copyToEmployeeDocuments($attachment, $type->id, null))->toThrow(RuntimeException::class, 'insert failed')
            ->and(Storage::disk('local')->allFiles("employee-documents/{$this->reporter->employee_id}"))->toBe([])
            ->and($attachment->refresh()->employee_document_id)->toBeNull();
    });
});

describe('signed links re-check access at download', function () {
    it('answers 404 alike for unknown and forbidden ids', function () {
        $attachment = attachToFaultReport($this->report);
        actingAsUser(userWithRoleList());

        $this->getJson("/api/v1/attachments/{$attachment->id}/download")->assertNotFound();
        $this->getJson('/api/v1/attachments/'.fake()->uuid().'/download')->assertNotFound();
    });

    it('refuses a valid signed URL once the signer lost access or was disabled', function (string $how) {
        $attachment = attachToFaultReport($this->report);
        $viewer = managerUserOf($this->department);
        actingAsUser($viewer);
        $url = $this->getJson("/api/v1/attachments/{$attachment->id}/download")->assertOk()->json('data.url');
        $this->get($url)->assertOk();

        match ($how) {
            'disabled' => $viewer->forceFill(['is_active' => false])->save(),
            'no longer manager' => $this->department->update(['manager_employee_id' => null]),
        };

        $this->get($url)->assertNotFound();
    })->with(['disabled', 'no longer manager']);

    it('answers a bad signature alike for a real and an unknown id (resolved after the signature check)', function () {
        $attachment = attachToFaultReport($this->report);

        $this->get("/api/v1/attachments/{$attachment->id}/file?signature=bad")->assertForbidden();
        $this->get('/api/v1/attachments/'.fake()->uuid().'/file?signature=bad')->assertForbidden();
    });
});
