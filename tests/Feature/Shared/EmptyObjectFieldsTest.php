<?php

declare(strict_types=1);

/*
 * An object field stays a JSON object on the wire: empty means `{}`, never `[]` (a PHP empty array would serialize as
 * a list). Audit-log old_values / new_values and the store import's summary.
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;
use Modules\Store\Enums\StoreImportStatus;
use Modules\Store\Models\StoreImport;

require_once dirname(__DIR__, 2).'/Security/StoreImport/StoreImportSupport.php';

it('sends empty audit old_values / new_values as {} (HR and the system admin views)', function () {
    $s = siWorld();
    app(AuditLogger::class)->record(AuditAction::Updated, old: [], new: [], meta: ['probe' => 'empty-object'], actorUserId: $s['hr']->id);
    $id = DB::table('audit_logs')->orderByDesc('occurred_at')->orderByDesc('id')->value('id');

    foreach ([$s['hr'], $s['sysadmin']] as $viewer) {
        Sanctum::actingAs($viewer);
        $body = (string) $this->getJson('/api/v1/audit-logs?per_page=100')->assertOk()->getContent();
        $row = collect(json_decode($body, false)->data)->firstWhere('id', $id);
        expect($row)->not->toBeNull()
            ->and($row->old_values)->toBeInstanceOf(stdClass::class)
            ->and($row->new_values)->toBeInstanceOf(stdClass::class)
            ->and(preg_match('/"old_values":\{\}/', $body))->toBe(1);
    }
});

it('sends an empty store-import summary as {}', function () {
    $s = siWorld();
    $import = StoreImport::query()->create([
        'uploaded_by_user_id' => $s['keeper']->id, 'file_name' => 'store.xlsx', 'file_size' => 10,
        'status' => StoreImportStatus::PreviewReady, 'summary' => [], 'preview_ready_at' => now(), 'expires_at' => now()->addMinutes(30),
    ]);

    Sanctum::actingAs($s['keeper']);
    $body = (string) $this->getJson("/api/v1/store/imports/{$import->id}")->assertOk()->getContent();
    expect(json_decode($body, false)->data->summary)->toBeInstanceOf(stdClass::class)
        ->and(str_contains($body, '"summary":{}'))->toBeTrue();
});
