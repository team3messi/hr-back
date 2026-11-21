<?php

declare(strict_types=1);

namespace Modules\Shared\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Shared\Models\AuditLog;

/**
 * @mixin AuditLog
 */
final class AuditLogResource extends JsonResource
{
    /** What a redacted value shows. */
    public const string HIDDEN = '[hidden]';

    /**
     * V11: field-name fragments whose VALUES are personal, free text or financial. Everyone with audit access sees
     * who / what / when / which fields; only HR sees these values.
     */
    private const array PRIVATE_FRAGMENTS = [
        // personal
        'national', 'birth', 'address', 'phone', 'email', 'photo', 'gender', 'full_name',
        // free text
        'note', 'reason', 'description', 'comment', 'response', 'body', 'text', 'subject', 'proposal', 'recommendation',
        'original_name', 'title',
        // financial
        'salary', 'wage', 'allowance', 'bank', 'iban', 'financial', 'amount', 'price', 'cost',
        // V21: outcomes and categories that reveal a person's case (warning level / decision, renewal decision,
        // the leave type of a recorded leave or balance adjustment, e.g. sick / maternity)
        'level', 'decision', 'leave_type',
        // review fix: attendance data and the medical-attachment flag
        'punched', 'fingerprint',
    ];

    /** V21: exact keys (a fragment would hide too much): a person's name. */
    private const array PRIVATE_KEYS = ['name', 'restricted'];

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $actor = $this->actor;
        $viewer = $request->user();
        $full = $viewer instanceof User && $viewer->hasRole(Role::Hr->value);

        return [
            'id' => $this->id,
            'occurred_at' => $this->occurred_at->toIso8601String(),
            'action' => $this->action->value,
            /** Who did it; null for system actions and anonymous events (e.g. failed logins). */
            'actor' => $actor === null ? null : ['id' => $actor->id, 'name' => $actor->name],
            'subject_type' => $this->subject_type,
            'subject_id' => $this->subject_id,
            /** Values of personal / free-text / financial fields are "[hidden]" unless you are HR (V11). */
            'old_values' => $full ? $this->old_values : $this->redact($this->old_values),
            'new_values' => $full ? $this->new_values : $this->redact($this->new_values),
            'meta' => $full ? $this->meta : $this->redact($this->meta),
            'ip_address' => $this->ip_address,
            'user_agent' => $this->user_agent,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $values
     * @return array<string, mixed>|null
     */
    private function redact(?array $values): ?array
    {
        if ($values === null) {
            return null;
        }

        foreach ($values as $key => $value) {
            if (is_array($value)) {
                /** @var array<string, mixed> $value */
                $values[$key] = $this->isPrivate($key) ? self::HIDDEN : $this->redact($value);

                continue;
            }

            if ($value !== null && ($this->isPrivate($key) || $this->isMedicalType($key, $value))) {
                $values[$key] = self::HIDDEN;
            }
        }

        return $values;
    }

    /** Review fix: a document's type reveals a medical report (the types restricted leave types file under). */
    private function isMedicalType(string|int $key, mixed $value): bool
    {
        if ($key !== 'document_type_id' || ! is_string($value)) {
            return false;
        }

        // Loaded once per request (kept on the request, so a long-running worker never serves a stale list).
        $attributes = app('request')->attributes;

        if (! $attributes->has('audit.medical_types')) {
            $attributes->set('audit.medical_types', DB::table('leave_types')->where('attachment_restricted', true)
                ->whereNotNull('attachment_document_type_id')->pluck('attachment_document_type_id')
                ->map(fn (mixed $id): string => is_scalar($id) ? (string) $id : '')->values()->all());
        }

        $types = $attributes->get('audit.medical_types');

        return is_array($types) && in_array($value, $types, true);
    }

    private function isPrivate(string|int $key): bool
    {
        $name = strtolower((string) $key);

        if (in_array($name, self::PRIVATE_KEYS, true)) {
            return true;
        }

        foreach (self::PRIVATE_FRAGMENTS as $fragment) {
            if (str_contains($name, $fragment)) {
                return true;
            }
        }

        return false;
    }
}
