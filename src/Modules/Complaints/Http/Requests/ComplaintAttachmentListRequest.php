<?php

declare(strict_types=1);

namespace Modules\Complaints\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Http\Requests\Concerns\InteractsWithVisibleComplaint;

/** A complaint's attachments (list) or one attachment's download link: the complainant or a current handler. */
final class ComplaintAttachmentListRequest extends FormRequest
{
    use InteractsWithVisibleComplaint;

    public function authorize(): bool
    {
        return $this->authorizeComplaintRoles([ViewerRole::Complainant, ViewerRole::Handler]);
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [];
    }
}
