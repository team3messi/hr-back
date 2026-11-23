<?php

declare(strict_types=1);

/*
 * BYPASS PROBE. Target: tests/Security/Exports/.
 * (1) export decision item 1 / the API contract (docs/DECISIONS.md): every export is audit-logged with who, list, filters and ROW COUNT.
 * Code: src/Modules/Exports/Actions/RequestExport.php:78-83 writes export.requested with row_count = null; RunExport
 * (src/Modules/Exports/Actions/RunExport.php:140-150) never records the count anywhere in audit_logs. The existing
 * spec only checks that the key exists.
 * SAFE: after the export ran, an export.* audit row carries row_count == exports.row_count.
 * (2) Decision round 2, L-A3: "every signed file route … refuses a link issued before their last password change".
 * Code: src/Modules/Shared/Http/Middleware/EnsureSignedRequesterUsable.php:24-31 checks only is_active and
 * must_change_password; ChangePassword (src/Modules/Identity/Actions/ChangePassword.php) revokes tokens but leaves
 * already-signed links valid. Scenario: the requester's password is changed (e.g. after a suspected compromise)
 * right after a download link was minted; the leaked link still opens the export within its 5 minutes.
 * SAFE: 403 for a link minted before the password change.
 * (3) Guards: file name / Content-Disposition fixed (no user input), xlsx and pdf metadata carry no user name.
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

require_once __DIR__.'/ExportsSupport.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->x = expWorld();
    $this->hr = expViewer($this->x, 'hr');
});

it('BYPASS audit: the export\'s row count reaches the audit log', function () {
    $id = expRun($this->hr, 'employees', []);
    $count = DB::table('exports')->where('id', $id)->value('row_count');
    expect($count)->toBeGreaterThan(0);

    $counts = DB::table('audit_logs')->where('action', 'like', 'export.%')->get()
        ->map(fn ($r) => json_decode((string) $r->meta, true)['row_count'] ?? null)->filter(fn ($v) => $v !== null)->values()->all();
    expect(in_array($count, $counts, false))->toBeTrue('BYPASS audit: no export.* audit row records the row count ('.json_encode($counts).')');
});

it('BYPASS L-A3: a download link minted before the requester changed their password still opens the file', function () {
    $id = expRun($this->hr, 'employees', []);
    $url = expLinkUrl(expLink($this->hr, $id)->assertOk());

    Sanctum::actingAs($this->hr->fresh());
    $new = 'Brand-New-Passw0rd-2026!';
    $this->postJson('/api/v1/auth/change-password', [
        'current_password' => 'password1', 'password' => $new, 'password_confirmation' => $new,
    ])->assertOk();
    app('auth')->forgetGuards();

    $this->travel(1)->minutes();
    expect($this->get($url)->status())->toBe(403, 'BYPASS L-A3: a link issued before the password change still opens the export');
});

it('BYPASS guard: fixed file name and no user name in xlsx / pdf metadata', function () {
    $marker = 'ZZQMETAUSER';
    $this->hr->forceFill(['name' => $marker.' HR'])->save();
    $hr = $this->hr->fresh();

    foreach (['xlsx', 'pdf'] as $format) {
        $this->travel(11)->minutes();
        $id = expRun($hr, 'contracts', [], $format);
        $file = expFetch(expLinkUrl(expLink($hr, $id)->assertOk()));
        expect($file->status())->toBe(200);
        expect((string) $file->headers->get('Content-Disposition'))->toMatch('/^attachment; filename="?export-contracts-\d{8}-\d{6}\.'.$format.'"?$/');
        $body = expBody($file);
        if ($format === 'pdf') {
            expect(str_starts_with($body, '%PDF'))->toBeTrue();
            expect(preg_match('/\/(Author|Creator|Producer)\s*\([^)]*'.$marker.'/', $body))->toBe(0, 'BYPASS: the requester name is in the PDF info');
        } else {
            $path = tempnam(sys_get_temp_dir(), 'exp').'.xlsx';
            file_put_contents($path, $body);
            $zip = new ZipArchive;
            expect($zip->open($path))->toBeTrue();
            foreach (['docProps/core.xml', 'docProps/app.xml'] as $part) {
                expect(str_contains((string) $zip->getFromName($part), $marker))->toBeFalse("BYPASS: the requester name is in {$part}");
            }
            $zip->close();
        }
    }
});
