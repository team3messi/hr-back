<?php

declare(strict_types=1);

/*
 * Security spec: R-02 / H-22 (owner): "A dedicated complaint key outside .env and outside the app
 * directory (a file or env var injected at deploy; a KMS is optional). Required in production, with a documented
 * offline backup and rotation procedure."
 *
 * CONTRACT fixed by these tests (config names for the project to wire into config/hr.php and .env.production.example):
 * config('hr.complaints.key') ← env HR_COMPLAINTS_KEY "base64:<32 random bytes>", same format as APP_KEY,
 * cipher config('app.cipher') (AES-256-CBC).
 * config('hr.complaints.key_file') ← env HR_COMPLAINTS_KEY_FILE absolute path to a file holding that same string
 * (must be outside base_path); used when hr.complaints.key is empty.
 * php artisan hr:production-check exits non-zero and names every failed check (owner H-22+): missing key /
 * key == APP_KEY / APP_DEBUG on / MAIL_MAILER log|array / local disk served.
 * It fails the deploy; the app still boots, but complaint features refuse to
 * work without a valid key.
 * The key is read lazily (when complaint data is first encrypted / decrypted), so setting the config at runtime works.
 *
 * Exploit today: anyone with APP_KEY (a shell on the app server, a backup holding .env) runs
 * Crypt::decryptString(<complaints.description>) and reads every complaint, every message and every file.
 */

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Modules\Complaints\Actions\Attachments\UploadComplaintAttachment;
use Modules\Complaints\Actions\Messages\PostComplaintMessage;
use Modules\Complaints\Enums\MessageAudience;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Models\ComplaintAttachment;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->rawKey = random_bytes(32);
    config(['hr.complaints.key' => 'base64:'.base64_encode($this->rawKey)]);
    $this->complaintsCrypt = new Encrypter($this->rawKey, (string) config('app.cipher'));
    $this->w = CoreWorld::build();
});

/** True when $payload opens with APP_KEY (the unsafe state). */
function opensWithAppKey(string $payload): bool
{
    try {
        Crypt::decryptString($payload);

        return true;
    } catch (DecryptException) {
        return false;
    }
}

it('H-22: complaint subject and description are encrypted with the dedicated complaints key, not APP_KEY', function () {
    $c = CoreWorld::file($this->w->employee, [$this->w->colleague]);
    $row = DB::table('complaints')->where('id', $c->id)->first(['subject', 'description']);

    expect(opensWithAppKey($row->description))->toBeFalse('H-22: APP_KEY alone decrypts the complaint description')
        ->and(opensWithAppKey($row->subject))->toBeFalse('H-22: APP_KEY alone decrypts the complaint subject')
        ->and($this->complaintsCrypt->decryptString($row->description))->toBe('Description text');
});

it('H-22: complaint message bodies use the dedicated key', function () {
    $c = CoreWorld::file($this->w->employee, [$this->w->colleague]);
    $m = app(PostComplaintMessage::class)->handle($c, $this->w->employee, ViewerRole::Complainant, MessageAudience::Shared, 'Secret detail');
    $raw = (string) DB::table('complaint_messages')->where('id', $m->id)->value('body');

    expect(opensWithAppKey($raw))->toBeFalse('H-22: APP_KEY alone decrypts complaint messages')
        ->and($this->complaintsCrypt->decryptString($raw))->toBe('Secret detail');
});

it('H-22: complaint attachment files and names use the dedicated key', function () {
    Storage::fake('local');
    $c = CoreWorld::file($this->w->employee, [$this->w->colleague]);
    $file = UploadedFile::fake()->createWithContent('evidence.pdf', "%PDF-1.4\nsecret evidence\n%%EOF");
    $a = app(UploadComplaintAttachment::class)->handle($c, $this->w->employee, ViewerRole::Complainant, $file, MessageAudience::Shared, null);

    $path = (string) ComplaintAttachment::query()->whereKey($a->id)->value('path');
    $onDisk = (string) Storage::disk('local')->get($path);
    $rawName = (string) DB::table('complaint_attachments')->where('id', $a->id)->value('original_name');

    expect(opensWithAppKey($onDisk))->toBeFalse('H-22: APP_KEY alone decrypts complaint files')
        ->and(opensWithAppKey($rawName))->toBeFalse('H-22: APP_KEY alone decrypts attachment names')
        ->and($this->complaintsCrypt->decryptString($onDisk))->toContain('secret evidence');
});

it('H-22: the production check fails without a complaints key', function () {
    config(['hr.complaints.key' => null, 'hr.complaints.key_file' => null]);
    $this->app['env'] = 'production';
    config(['app.env' => 'production']); // BE-02 setup re-alignment (2026-11-24): the check also reads config('app.env')

    $this->artisan('hr:production-check')->expectsOutputToContain('HR_COMPLAINTS_KEY')->assertFailed();
});

it('H-22: the production check fails when the complaints key equals APP_KEY', function () {
    config(['hr.complaints.key' => config('app.key')]);
    $this->app['env'] = 'production';
    config(['app.env' => 'production']); // BE-02 setup re-alignment (2026-11-24): the check also reads config('app.env')

    $this->artisan('hr:production-check')->expectsOutputToContain('HR_COMPLAINTS_KEY')->assertFailed();
});

/*
 * P-B07 (Med, deployment). .env.example ships MAIL_MAILER=log: in production every mail, including the emailed
 * password-reset links of sensitive accounts (V7), lands in storage/logs/laravel.log; a log reader takes over the CEO.
 * Safe: the production check refuses mail drivers log / array.
 */
it('P-B07: the production check refuses the log and array mail drivers', function (string $driver) {
    config(['mail.default' => $driver]);
    $this->app['env'] = 'production';
    config(['app.env' => 'production']); // BE-02 setup re-alignment (2026-11-24): the check also reads config('app.env')

    $this->artisan('hr:production-check')->expectsOutputToContain('MAIL_MAILER')->assertFailed();
})->with(['log', 'array']);

it('production check baseline: a correct production configuration passes', function () {
    config([
        'app.debug' => false,
        'mail.default' => 'smtp',
        'hr.complaints.key' => 'base64:'.base64_encode(random_bytes(32)),
        'filesystems.disks.local.serve' => false, 'hr.auth.refresh_cookie.secure' => true, 'cors.allowed_origins' => ['https://hr.example.com'], 'hr.frontend_url' => 'https://hr.example.com',
    ]);
    $this->app['env'] = 'production';
    config(['app.env' => 'production']); // BE-02 setup re-alignment (2026-11-24): the check also reads config('app.env')
    // Setup re-alignment (security review, 2026-11-23, demo-account check): the factory's default password is a demo one, so
    // the baseline world's users get strong passwords; the assertion is unchanged.
    DB::table('users')->update(['password' => Hash::make('Str0ng-'.bin2hex(random_bytes(8)))]);

    $this->artisan('hr:production-check')->assertSuccessful();
});

it('H-22+: the production check fails with APP_DEBUG on or the private disk served', function (array $bad, string $name) {
    config([
        'app.debug' => false, 'mail.default' => 'smtp', 'filesystems.disks.local.serve' => false, 'hr.auth.refresh_cookie.secure' => true, 'cors.allowed_origins' => ['https://hr.example.com'], 'hr.frontend_url' => 'https://hr.example.com',
        'hr.complaints.key' => 'base64:'.base64_encode(random_bytes(32)), ...$bad,
    ]);
    $this->app['env'] = 'production';
    config(['app.env' => 'production']); // BE-02 setup re-alignment (2026-11-24): the check also reads config('app.env')

    $this->artisan('hr:production-check')->expectsOutputToContain($name)->assertFailed();
})->with([
    'debug on' => [['app.debug' => true], 'APP_DEBUG'],
    'local disk served' => [['filesystems.disks.local.serve' => true], 'serve'],
]);

it('H-22+: complaint filing refuses to work without a valid complaints key (nothing stored in the clear)', function () {
    config(['hr.complaints.key' => null, 'hr.complaints.key_file' => null]);

    $status = null;
    try {
        Sanctum::actingAs($this->w->employee);
        $status = $this->postJson('/api/v1/complaints', [
            'level' => 'normal', 'accused' => [['type' => 'employee', 'id' => $this->w->colleague->employee_id]],
            'subject' => 'S', 'description' => 'D',
        ])->status();
    } catch (Throwable) {
        $status = 500;
    }

    expect($status)->not->toBe(201, 'H-22+: a complaint was filed without a complaints key')
        ->and(DB::table('complaints')->count())->toBe(0);
});
