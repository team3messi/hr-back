<?php

declare(strict_types=1);

namespace Modules\Custody\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Modules\Custody\Enums\ReturnCondition;
use Modules\Identity\Enums\Permission;
use Modules\Requests\Services\AttachmentStore;

/** The storekeeper records a return (custody.manage). */
final class ReturnCustodyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permission::CustodyManage->value) ?? false;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** Decimal (max 3 places), > 0 and ≤ the quantity still held. */
            'quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            /** good (back to stock) | damaged (Administration decides) */
            'condition' => ['required', Rule::enum(ReturnCondition::class)],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            /** Optional proof of receipt (a signed paper, a photo of the items): PDF, JPG or PNG, max 10 MB (V60). */
            'file' => ['sometimes', 'nullable', ...AttachmentStore::rules()],
        ];
    }

    public function quantity(): string
    {
        return $this->string('quantity')->toString();
    }

    public function condition(): ReturnCondition
    {
        return ReturnCondition::from($this->string('condition')->toString());
    }

    /** The proof of receipt, when one was sent (V60: optional). */
    public function uploadedFile(): ?UploadedFile
    {
        $file = $this->file('file');

        return $file instanceof UploadedFile ? $file : null;
    }

    public function notes(): ?string
    {
        return $this->filled('notes') ? $this->string('notes')->toString() : null;
    }
}
