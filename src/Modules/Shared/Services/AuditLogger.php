<?php

declare(strict_types=1);

namespace Modules\Shared\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use LogicException;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;

/**
 * Writes audit entries. Model changes are recorded automatically by the Auditable trait;
 * other events (logins, downloads, settings) call record() directly.
 */
final class AuditLogger
{
    /** Attributes never written to the audit log, for every model. */
    private const array ALWAYS_EXCLUDED = ['password', 'remember_token', 'created_at', 'updated_at'];

    public function __construct(private readonly Request $request) {}

    /**
     * @param  array<string, mixed>|null  $old
     * @param  array<string, mixed>|null  $new
     * @param  array<string, mixed>  $meta
     */
    public function record(
        AuditAction $action,
        ?Model $subject = null,
        ?array $old = null,
        ?array $new = null,
        array $meta = [],
        ?string $actorUserId = null,
    ): AuditLog {
        if ($subject !== null && self::isComplaintSubject($subject)) {
            // Phase 5: complaints never enter audit_logs (administration and system_admin read it); they have
            // their own access log. Even the existence of a confidential complaint must not leak here.
            throw new LogicException('Complaints are never written to the audit log; use the complaint access log.');
        }

        $actorId = $actorUserId ?? Auth::id();

        return AuditLog::query()->create([
            'occurred_at' => now(),
            'actor_user_id' => is_string($actorId) ? $actorId : null,
            'action' => $action,
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'old_values' => $old,
            'new_values' => $new,
            'meta' => $meta === [] ? null : $meta,
            'ip_address' => $this->request->ip(),
            'user_agent' => $this->request->userAgent(),
        ]);
    }

    public static function isComplaintSubject(Model $subject): bool
    {
        return str_starts_with($subject::class, 'Modules\\Complaints\\');
    }

    /**
     * Records a created / updated / deleted / restored model event.
     *
     * @param  list<string>  $excluded
     */
    public function recordModelEvent(AuditAction $action, Model $model, array $excluded = []): void
    {
        $excluded = [...self::ALWAYS_EXCLUDED, ...$excluded];

        [$old, $new] = match ($action) {
            AuditAction::Created => [null, $this->filter($model->getAttributes(), $excluded)],
            AuditAction::Updated => $this->updatedValues($model, $excluded),
            AuditAction::Deleted => [$this->filter($model->getAttributes(), $excluded), null],
            default => [null, null],
        };

        if ($action === AuditAction::Updated && $new === []) {
            return; // only excluded attributes (e.g. timestamps) changed
        }

        $this->record($action, $model, $old, $new);
    }

    /**
     * @param  list<string>  $excluded
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function updatedValues(Model $model, array $excluded): array
    {
        $new = $this->filter($model->getChanges(), $excluded);
        $previous = $model->getPrevious();
        $old = array_intersect_key($previous, $new);

        return [$old, $new];
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $excluded
     * @return array<string, mixed>
     */
    private function filter(array $attributes, array $excluded): array
    {
        return array_diff_key($attributes, array_flip($excluded));
    }
}
