<?php

declare(strict_types=1);

namespace Modules\Complaints\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Http\Requests\Concerns\InteractsWithVisibleComplaint;
use Modules\Shared\Http\Requests\Concerns\HasPagination;

/** A complaint's messages: the complainant (shared ones) or a current handler (all). Anyone else: 404. */
final class ComplaintMessageListRequest extends FormRequest
{
    use HasPagination;
    use InteractsWithVisibleComplaint;

    public function authorize(): bool
    {
        return $this->authorizeComplaintRoles([ViewerRole::Complainant, ViewerRole::Handler]);
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return $this->paginationRules();
    }
}
