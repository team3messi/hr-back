<?php

declare(strict_types=1);

namespace Modules\Circulars\Actions;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Circulars\Enums\CircularScope;
use Modules\Circulars\Events\CircularPublished;
use Modules\Circulars\Models\Circular;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Requests\Services\AttachmentStore;
use Modules\Shared\Services\DocumentNumber;
use Throwable;

/**
 * Publishes a circular (§8): numbered CR-YYYY-NNNN, recipients frozen now (active employees; their department as
 * of today), never the author. Scopes: department = the manager's department subtree; department_heads = the
 * current managers of active departments (acknowledgment always required); all_employees; departments = the chosen
 * departments' subtrees. Recipients are notified after commit.
 */
final readonly class PublishCircular
{
    public function __construct(
        private DocumentNumber $numbers,
        private AttachmentStore $attachments,
    ) {}

    /**
     * @param  list<string>  $departmentIds  scope departments
     * @param  list<UploadedFile>  $files
     */
    public function handle(User $author, CircularScope $scope, ?Department $department, array $departmentIds, bool $requiresAcknowledgment, string $title, string $body, array $files): Circular
    {
        $stored = [];

        try {
            $circular = DB::transaction(function () use ($author, $scope, $department, $departmentIds, $requiresAcknowledgment, $title, $body, $files, &$stored): Circular {
                $recipients = $this->recipients($scope, $department, $departmentIds, $author);

                if ($recipients === []) {
                    throw ValidationException::withMessages(['scope' => __('circulars.no_recipients')]);
                }

                $circular = Circular::query()->create([
                    'number' => $this->numbers->next('circular', 'CR'),
                    'author_user_id' => $author->id,
                    'scope' => $scope,
                    'department_id' => $scope === CircularScope::Department ? $department?->id : null,
                    'department_ids' => $scope === CircularScope::Departments ? $departmentIds : null,
                    'requires_acknowledgment' => $scope === CircularScope::DepartmentHeads || $requiresAcknowledgment,
                    'title' => $title,
                    'body' => $body,
                    'published_at' => now(),
                ]);

                $now = now();
                $circular->recipients()->insert(array_map(fn (array $r): array => [
                    'id' => (string) Str::uuid7(),
                    'circular_id' => $circular->id,
                    'employee_id' => $r['id'],
                    'department_id' => $r['department_id'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $recipients));

                foreach ($files as $file) {
                    $stored[] = $this->attachments->store($circular, $file, $author)->file_path;
                }

                CircularPublished::dispatch($circular->id);

                return $circular;
            });
        } catch (Throwable $e) {
            foreach ($stored as $path) {
                Storage::disk(AttachmentStore::DISK)->delete($path);
            }

            throw $e;
        }

        return $circular->load('attachments');
    }

    /**
     * @param  list<string>  $departmentIds
     * @return list<array{id: string, department_id: string}>
     */
    private function recipients(CircularScope $scope, ?Department $department, array $departmentIds, User $author): array
    {
        $query = Employee::query()->where('status', EmployeeStatus::Active)
            ->when($author->employee_id !== null, fn (Builder $q) => $q->whereKeyNot($author->employee_id));

        match ($scope) {
            CircularScope::Department => $query->whereIn('department_id', $department?->subtreeIds() ?? []),
            CircularScope::Departments => $query->whereIn('department_id', Department::subtreeIdsOf($departmentIds)),
            CircularScope::DepartmentHeads => $query->whereIn('id', Department::query()->where('is_active', true)->whereNotNull('manager_employee_id')->select('manager_employee_id')),
            CircularScope::AllEmployees => null,
        };

        return array_values($query->get(['id', 'department_id'])
            ->map(fn (Employee $e): array => ['id' => $e->id, 'department_id' => $e->department_id])
            ->all());
    }
}
