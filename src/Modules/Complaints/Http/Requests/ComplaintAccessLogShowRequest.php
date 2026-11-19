<?php

declare(strict_types=1);

namespace Modules\Complaints\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Http\Requests\Concerns\InteractsWithVisibleComplaint;
use Modules\Identity\Enums\Role;
use Modules\Shared\Http\Requests\Concerns\HasPagination;

/**
 * One complaint's access log: its CURRENT handlers, or the owner (metadata oversight of every complaint, plan §2).
 * Never the complainant, an earlier handler or anyone else (404).
 */
final class ComplaintAccessLogShowRequest extends FormRequest
{
    use HasPagination;
    use InteractsWithVisibleComplaint;

    public function authorize(): bool
    {
        if ($this->viewer()->hasRole(Role::Owner->value)) {
            return $this->authorizeComplaintRoles(ViewerRole::cases());
        }

        return $this->authorizeComplaintRoles([ViewerRole::Handler]);
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return $this->paginationRules();
    }
}
