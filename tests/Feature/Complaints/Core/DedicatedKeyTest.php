<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Complaints\Actions\Attachments\UploadComplaintAttachment;
use Modules\Complaints\Enums\MessageAudience;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Models\Complaint;
use Modules\Complaints\Services\ComplaintCrypt;
use Modules\Shared\Models\AuditLog;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

/* H-22: the dedicated complaints key (normal-gate side) and the one-off complaints:reencrypt command. */

beforeEach(function () {
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();
});

it('reads the key from the key file when the env key is empty, and refuses a missing key or APP_KEY', function () {
    $file = tempnam(sys_get_temp_dir(), 'hrck');
    file_put_contents($file, 'base64:'.base64_encode(random_bytes(32))."\n");
    config(['hr.complaints.key' => null, 'hr.complaints.key_file' => $file]);

    $crypt = app(ComplaintCrypt::class);
    expect($crypt->decryptString($crypt->encryptString('x')))->toBe('x');

    config(['hr.complaints.key_file' => null]);
    expect(fn () => $crypt->encryptString('x'))->toThrow(RuntimeException::class);

    config(['hr.complaints.key' => config('app.key')]);
    expect(fn () => $crypt->encryptString('x'))->toThrow(RuntimeException::class);
    unlink($file);
});

it('moves APP_KEY-encrypted complaint data to the dedicated key, idempotently and audited', function () {
    Storage::fake('local');
    $c = CoreWorld::file($this->w->employee, [$this->w->colleague]);
    $a = app(UploadComplaintAttachment::class)->handle($c, $this->w->employee, ViewerRole::Complainant,
        UploadedFile::fake()->createWithContent('e.pdf', "%PDF-1.4\nlegacy\n%%EOF"), MessageAudience::Shared, null);

    // Simulate data written before the dedicated key existed (APP_KEY).
    DB::statement('ALTER TABLE complaints DISABLE TRIGGER complaints_guard');
    DB::table('complaints')->where('id', $c->id)->update(['description' => Crypt::encryptString('Legacy description')]);
    DB::statement('ALTER TABLE complaints ENABLE TRIGGER complaints_guard');
    Storage::disk('local')->put($a->path, Crypt::encryptString('legacy file'));

    $this->artisan('complaints:reencrypt')->assertSuccessful();

    $crypt = app(ComplaintCrypt::class);
    $raw = (string) DB::table('complaints')->where('id', $c->id)->value('description');
    expect($crypt->decryptString($raw))->toBe('Legacy description')
        ->and(Complaint::query()->findOrFail($c->id)->description)->toBe('Legacy description')
        ->and($crypt->decryptString((string) Storage::disk('local')->get($a->path)))->toBe('legacy file')
        ->and(AuditLog::query()->where('meta->operation', 'complaints_reencrypted')->exists())->toBeTrue();

    $this->artisan('complaints:reencrypt')->expectsOutputToContain('Re-encrypted values: 0, files: 0')->assertSuccessful();
    expect(Complaint::query()->findOrFail($c->id)->subject)->toBe('Subject text');
});

it('refuses any alias of APP_KEY or a previous app key as the complaints key (byte comparison)', function () {
    $crypt = app(ComplaintCrypt::class);

    config(['hr.complaints.key' => rtrim((string) config('app.key'), '=')]);
    expect(fn () => $crypt->encryptString('x'))->toThrow(RuntimeException::class);

    $previous = 'base64:'.base64_encode(random_bytes(32));
    config(['app.previous_keys' => [$previous], 'hr.complaints.key' => $previous]);
    expect(fn () => $crypt->encryptString('x'))->toThrow(RuntimeException::class);
});
