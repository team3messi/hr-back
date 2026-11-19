<?php

declare(strict_types=1);

namespace Modules\Shared\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;

/**
 * Records every create / update / delete (and restore, for soft-deleting models) in the audit log.
 *
 * Models may override auditExcluded() to keep extra attributes out of the log.
 *
 * @mixin Model
 */
trait Auditable
{
    public static function bootAuditable(): void
    {
        static::created(fn (Model $model) => self::audit(AuditAction::Created, $model));
        static::updated(fn (Model $model) => self::audit(AuditAction::Updated, $model));
        static::deleted(fn (Model $model) => self::audit(AuditAction::Deleted, $model));

        if (in_array(SoftDeletes::class, class_uses_recursive(static::class), true)) {
            static::registerModelEvent('restored', fn (Model $model) => self::audit(AuditAction::Restored, $model));
        }
    }

    /** @return list<string> */
    public function auditExcluded(): array
    {
        return [];
    }

    private static function audit(AuditAction $action, Model $model): void
    {
        /** @var self&Model $model */
        app(AuditLogger::class)->recordModelEvent($action, $model, $model->auditExcluded());
    }
}
