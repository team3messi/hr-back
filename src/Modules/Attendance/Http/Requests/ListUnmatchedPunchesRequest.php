<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Identity\Enums\Permission;
use Modules\Shared\Http\Requests\Concerns\HasPagination;

/** Paginated unmatched fingerprint IDs. Requires `attendance.manage`. */
final class ListUnmatchedPunchesRequest extends FormRequest
{
    use HasPagination;

    public function authorize(): bool
    {
        return $this->user()?->can(Permission::AttendanceManage->value) ?? false;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return $this->paginationRules();
    }
}
