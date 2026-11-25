<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (decision W-3 / W-4, docs/DECISIONS.md; G-41, V11, files rule A.18;
 * security review, 2026-11-23). Target: tests/Security/Frontend/. Written from the triage answers only (not from the implementation):
 * W-3 POST /api/v1/me/photo {photo}: the caller's OWN photo only, audited (the upload rules of POST employees/{id}/photo:
 * jpg/png content-checked, size limit).
 * W-4 PATCH /api/v1/me/profile: whitelist phone and address only; never email (the G-41 flow stays the only way); audited.
 * Contract note: any other key in the body is ignored or refused (422), never applied; an account without an employee
 * record gets 403/404/422 (never a 5xx); the audit row's subject is the caller's employee record; phone/address values
 * are personal, so they are `[hidden]` for the system admin in audit values (V11).
 * Tagged: fails today (the routes do not exist: 404).
 */

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

function selfServiceActingAs(User $u): void
{
    app('auth')->forgetGuards();
    Sanctum::actingAs($u->fresh());
}

function uploadOwnPhoto(User $u, array $body): TestResponse
{
    selfServiceActingAs($u);

    return test()->withHeaders(['Accept' => 'application/json'])->post('/api/v1/me/photo', $body);
}

function updateOwnProfile(User $u, array $body): TestResponse
{
    selfServiceActingAs($u);

    return test()->patchJson('/api/v1/me/profile', $body);
}

function selfServicePng(): UploadedFile
{
    return UploadedFile::fake()->image('me.png', 64, 64);
}

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-23 10:00:00');
    Storage::fake('local');
    $this->w = CoreWorld::build();
    $this->me = $this->w->employee;               // an ordinary employee
    $this->other = $this->w->colleague->employee; // someone else
});

it('W-3: POST me/photo changes the caller\'s own photo only (an employee_id in the body is ignored) and is audited', function () {
    $otherBefore = $this->other->fresh()->photo_path;
    $r = uploadOwnPhoto($this->me, ['photo' => selfServicePng(), 'employee_id' => $this->other->id]);
    expect($r->status())->toBeIn([200, 201, 204], 'W-3: POST me/photo answered '.$r->status());
    expect($this->me->employee->fresh()->photo_path)->not->toBeNull('W-3: the caller\'s photo was not stored')
        ->and($this->other->fresh()->photo_path)->toBe($otherBefore, 'W-3: another employee\'s photo changed');
    expect(DB::table('audit_logs')->where('actor_user_id', $this->me->id)->where('subject_id', $this->me->employee_id)->exists())
        ->toBeTrue('W-3: the photo change is not audited (actor = the caller, subject = own record)');
});

it('W-3: HR uses me/photo for itself only; it never reaches another record', function () {
    $otherBefore = $this->other->fresh()->photo_path;
    expect(uploadOwnPhoto($this->w->hr, ['photo' => selfServicePng(), 'employee_id' => $this->other->id])->status())->toBeIn([200, 201, 204]);
    expect($this->other->fresh()->photo_path)->toBe($otherBefore)
        ->and($this->w->hr->employee->fresh()->photo_path)->not->toBeNull();
});

it('W-3: the upload rules hold: a text file named .png and an oversized image are refused (422), nothing stored', function () {
    $fake = UploadedFile::fake()->createWithContent('me.png', '<?php echo "not an image";');
    $big = UploadedFile::fake()->image('big.png', 64, 64)->size(6000);
    foreach (['disguised text' => $fake, 'oversized' => $big] as $what => $file) {
        $r = uploadOwnPhoto($this->me, ['photo' => $file]);
        expect($r->status())->toBe(422, "W-3: a {$what} upload answered {$r->status()}");
    }
    expect($this->me->employee->fresh()->photo_path)->toBeNull('W-3: a refused upload was stored');
});

it('W-4: PATCH me/profile applies phone and address only; email and every other field never change', function () {
    $before = $this->me->employee->fresh();
    $body = [
        'phone' => '07709998877', 'address' => 'Street 12, Baghdad',
        'email' => 'taken-over@evil.test', 'department_id' => $this->w->hrd->id, 'job_title_id' => null,
        'hire_date' => '2001-01-01', 'employment_type' => 'trainee', 'status' => 'terminated', 'salary' => '9999999.00',
        'national_id_number' => 'NID-FORGED', 'full_name_en' => 'Forged Name', 'employee_number' => 'X-1',
    ];
    $r = updateOwnProfile($this->me, $body);
    expect($r->status())->toBeIn([200, 422], 'W-4: PATCH me/profile answered '.$r->status());
    if ($r->status() === 422) { // refusing the non-whitelisted keys is fine; then the whitelisted call alone must work
        expect(updateOwnProfile($this->me, ['phone' => '07709998877', 'address' => 'Street 12, Baghdad'])->status())->toBe(200);
    }
    $after = $this->me->employee->fresh();
    expect($after->phone)->toBe('07709998877')->and($after->address)->toBe('Street 12, Baghdad');
    foreach (['email', 'department_id', 'job_title_id', 'hire_date', 'employment_type', 'status', 'national_id_number', 'full_name_en', 'employee_number'] as $f) {
        expect(json_encode($after->{$f}))->toBe(json_encode($before->{$f}), "W-4: me/profile changed `{$f}`");
    }
    expect($this->me->fresh()->email)->toBe($this->me->email, 'W-4: the login email changed');
    if (DB::getSchemaBuilder()->hasTable('email_changes')) {
        expect(DB::table('email_changes')->where('new_email', 'taken-over@evil.test')->exists())->toBeFalse('W-4: me/profile started an email change (G-41 is the only path)');
    }
    $contract = DB::getSchemaBuilder()->hasColumn('contracts', 'salary') ? DB::table('contracts')->where('salary', '9999999.00')->exists() : false;
    expect($contract)->toBeFalse('W-4: me/profile wrote a salary');
});

it('W-4: the change is audited for the caller\'s own record; the system admin never reads the phone or address values', function () {
    expect(updateOwnProfile($this->me, ['phone' => '07705554433', 'address' => 'SELF_SERVICE_ADDRESS_MARK street'])->status())->toBe(200);
    expect(DB::table('audit_logs')->where('actor_user_id', $this->me->id)->where('subject_id', $this->me->employee_id)->exists())
        ->toBeTrue('W-4: the profile change is not audited');

    selfServiceActingAs($this->w->sysadmin);
    $body = (string) test()->getJson('/api/v1/audit-logs?per_page=100')->assertOk()->getContent();
    expect(str_contains($body, '07705554433'))->toBeFalse('W-4: the system admin reads the new phone')
        ->and(str_contains($body, 'SELF_SERVICE_ADDRESS_MARK'))->toBeFalse('W-4: the system admin reads the new address');
});

it('W-3 / W-4: an account without an employee record is refused cleanly (403/404/422, never a 5xx)', function () {
    expect(updateOwnProfile($this->me, ['phone' => '07701112222'])->status())->toBe(200, 'setup: me/profile does not exist yet'); // the routes exist
    foreach (['photo' => fn () => uploadOwnPhoto($this->w->sysadmin, ['photo' => selfServicePng()]), 'profile' => fn () => updateOwnProfile($this->w->sysadmin, ['phone' => '0770'])] as $what => $call) {
        $s = $call()->status();
        expect($s)->toBeIn([403, 404, 422], "W-3/W-4: the system admin's me/{$what} answered {$s}");
    }
    expect(Employee::query()->whereNotNull('photo_path')->count())->toBe(0);
});
