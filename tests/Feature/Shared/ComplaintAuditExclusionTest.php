<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Modules\Complaints\Testing\FakeComplaintSubject;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;
use Modules\Shared\Services\AuditLogger;

require_once __DIR__.'/../../Fixtures/FakeComplaintSubject.php';

it('refuses to write any complaint subject to the audit log (Phase 5)', function () {
    $complaint = new FakeComplaintSubject;
    $complaint->id = '019a0000-0000-7000-8000-000000000001';

    expect(fn () => app(AuditLogger::class)->record(AuditAction::Updated, $complaint))->toThrow(LogicException::class)
        ->and(AuditLogger::isComplaintSubject(new class extends Model {}))->toBeFalse()
        ->and(AuditLog::query()->count())->toBe(0);
});
