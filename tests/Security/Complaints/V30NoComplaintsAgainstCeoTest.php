<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (owner decision V30, docs/DECISIONS.md; FULL tier, security review, 2026-11-24).
 * DECIDED (V30): complaints against the CEO are not supported (there is no company owner). The CEO cannot be named as
 * the accused, directly or through a department the CEO manages (422); the CEO is not offered in the accused picker.
 * The CEO's own complaint against HR staff or the HR department still goes to the Deputy alone, shown as "handled by
 * the Deputy". Complaints already filed against the CEO stay with the Deputy until closed. Supersedes V2 for new ones.
 * Pins:
 *  (1) naming the CEO → 422 with a clear message; no complaint, party, notification or access-log row; through every
 *      field that names a party: an accused employee, a department the CEO manages ("the CEO's office"), the CEO
 *      among several accused, the level preview; a raise to ceo_accused of an ordinary complaint is refused too;
 *  (2) GET complaints/accused-options never offers the CEO or a department the CEO manages (also when searched);
 *  (3) the CEO's own complaint against HR staff / the HR department: level ceo_accused (wire value), the Deputy
 *      alone; handled_by reads as the Deputy, never "Owner";
 *  (4) complaints filed against the CEO before V30 stay with the Deputy, visible and workable (message, close);
 *  (5) no "owner" route, role, channel, setting or API text remains; legacy owner delegation rows never load;
 *  (seat) whoever holds the CEO seat at filing time is refused; the former CEO may be named.
 * Accepted 2026-11-24 (security review): untagged guards. Bypass probes at the end (P-V30a: L-V30a, re-verified and accepted 2026-11-24; all untagged).
 * World: tests/Feature/Complaints/Core/Support/CoreWorld.php (gm ⊃ it; hrd is_admin_hr; ops; ceo in gm; deputy in ops).
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Modules\Complaints\Enums\ComplaintChannel;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Models\Complaint;
use Modules\Complaints\Models\ComplaintDelegation;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-24 10:00:00');
    $this->w = CoreWorld::build();
    // "The CEO's office": a department the CEO manages.
    $this->office = Department::factory()->create(['manager_employee_id' => $this->w->ceo->employee_id]);
});

function v30As(User $u): void
{
    app('auth')->forgetGuards();
    Sanctum::actingAs($u->fresh());
}

/** @return array<string, int> */
function v30Counts(): array
{
    return [
        'complaints' => DB::table('complaints')->count(),
        'parties' => DB::table('complaint_parties')->count(),
        'notifications' => DB::table('notifications')->count(),
        'access_logs' => DB::table('complaint_access_logs')->count(),
    ];
}

/** @param list<array{type: string, id: string}> $accused */
function v30File(User $u, array $accused, string $level = 'normal', array $headers = []): TestResponse
{
    v30As($u);
    DB::beginTransaction();
    try {
        $r = test()->postJson('/api/v1/complaints', ['level' => $level, 'subject' => 'S', 'description' => 'D', 'accused' => $accused], $headers);
        DB::commit();
    } catch (Throwable $e) {
        DB::rollBack();

        throw $e;
    }

    return $r;
}

function v30Emp(User $u): array
{
    return ['type' => 'employee', 'id' => (string) $u->employee_id];
}

function v30Dept(Department $d): array
{
    return ['type' => 'department', 'id' => (string) $d->id];
}

/** A complaint against the CEO as V2 filed it (before V30): ceo_accused, Deputy channel, the CEO as party. */
function v30LegacyAgainstCeo(stdClass|CoreWorld $w): Complaint
{
    $c = Complaint::factory()->level(ComplaintLevel::CeoAccused)->create([
        'complainant_employee_id' => $w->employee->employee_id,
        'submitted_by_user_id' => $w->employee->id,
        'routing_department_id' => $w->employee->employee->department_id,
        'routing_manager_employee_id' => $w->itManager->employee_id,
        'submitted_at' => now()->subDays(3),
    ]);
    DB::table('complaint_parties')->insert([
        'id' => (string) Str::uuid(), 'complaint_id' => $c->id, 'party_type' => 'employee', 'employee_id' => $w->ceo->employee_id,
        'department_id' => null, 'forced_level' => 'ceo_accused', 'forced_reason' => 'ceo', 'created_at' => now()->subDays(3),
    ]);

    return $c->refresh();
}

describe('V30 (1): naming the CEO is refused', function () {
    it('refuses the CEO through every party field (422, clear message, nothing stored or sent)', function (string $case) {
        $accused = match ($case) {
            'the CEO' => [v30Emp($this->w->ceo)],
            'the CEO among several' => [v30Emp($this->w->colleague), v30Emp($this->w->ceo)],
            'the CEO\'s office' => [v30Dept($this->office)],
            'the office among several' => [v30Dept($this->w->ops), v30Dept($this->office)],
        };
        foreach (['normal', 'confidential', 'very_confidential'] as $level) {
            $before = v30Counts();
            $r = v30File($this->w->employee, $accused, $level, ['Accept-Language' => 'en']);
            $message = (string) json_encode($r->json('errors'));
            expect($r->status())->toBe(422, "V30 (1) {$case} / {$level}: answered {$r->status()}")
                ->and(str_contains(strtolower($message), 'ceo'))->toBeTrue("V30 (1) {$case} / {$level}: the message does not say why (CEO): {$message}")
                ->and(v30Counts())->toBe($before, "V30 (1) {$case} / {$level}: something was stored or sent");
        }
    })->with(['the CEO', 'the CEO among several', 'the CEO\'s office', 'the office among several']);

    it('refuses the CEO in Arabic too, with an Arabic message', function () {
        $r = v30File($this->w->employee, [v30Emp($this->w->ceo)], 'normal', ['Accept-Language' => 'ar']);
        expect($r->status())->toBe(422)
            ->and((bool) preg_match('/\p{Arabic}/u', (string) json_encode($r->json('errors'), JSON_UNESCAPED_UNICODE)))->toBeTrue('V30 (1): the Arabic message is missing');
    });

    it('refuses the CEO from every filer (HR, the Deputy, a manager, the CEO\'s own office staff)', function (string $who) {
        $filer = match ($who) {
            'hr' => $this->w->hr,
            'deputy' => $this->w->deputy,
            'gm manager' => $this->w->gmManager,
            'office staff' => CoreWorld::user($this->office),
        };
        $before = v30Counts();
        $r = v30File($filer, [v30Emp($this->w->ceo)]);
        expect($r->status())->toBe(422, "V30 (1) filer {$who}: answered {$r->status()}")
            ->and(v30Counts())->toBe($before);
    })->with(['hr', 'deputy', 'gm manager', 'office staff']);

    it('the level preview refuses the CEO and the CEO\'s office (422)', function (string $case) {
        v30As($this->w->employee);
        $before = v30Counts();
        $r = $this->postJson('/api/v1/complaints/level-preview', ['accused' => [$case === 'ceo' ? v30Emp($this->w->ceo) : v30Dept($this->office)]]);
        expect($r->status())->toBe(422, "V30 (1) preview {$case}: answered {$r->status()}")
            ->and(v30Counts())->toBe($before);
    })->with(['ceo', 'office']);

    it('an ordinary complaint cannot be raised to ceo_accused (422, level unchanged)', function () {
        $c = CoreWorld::file($this->w->employee, [$this->w->colleague]);
        v30As($this->w->itManager);
        $r = $this->postJson("/api/v1/complaints/{$c->id}/raise", ['level' => 'ceo_accused', 'reason' => 'x']);
        expect($r->status())->toBe(422)
            ->and($c->refresh()->level)->toBe(ComplaintLevel::Normal);
    });

    it('whoever holds the CEO seat at filing time is refused; the former CEO may be named', function () {
        $former = $this->w->ceo;
        $former->removeRole('ceo');
        $new = CoreWorld::user($this->w->gm, ['ceo']);
        $refused = v30File($this->w->employee, [v30Emp($new)]);
        expect($refused->status())->toBe(422, 'V30 seat: naming the new CEO answered '.$refused->status());
        $ok = v30File($this->w->employee, [v30Emp($former)]);
        expect($ok->status())->toBe(201, 'V30 seat: naming the former CEO answered '.$ok->status())
            ->and($ok->json('data.level'))->not->toBe('ceo_accused');
    });
});

describe('V30 (2): the accused picker', function () {
    it('never offers the CEO or a department the CEO manages, also when searched', function () {
        $ceoEmployee = $this->w->ceo->employee;
        $searches = [null, $ceoEmployee->employee_number, (string) $ceoEmployee->full_name_ar, (string) ($this->office->name_ar ?? ''), (string) ($this->office->name_en ?? '')];
        foreach ($searches as $search) {
            v30As($this->w->employee);
            $url = '/api/v1/complaints/accused-options'.($search === null || $search === '' ? '' : '?search='.urlencode($search));
            $r = $this->getJson($url)->assertOk();
            $ids = collect((array) $r->json('data.employees'))->pluck('id')->merge(collect((array) $r->json('data.departments'))->pluck('id'))->all();
            expect(in_array($this->w->ceo->employee_id, $ids, true))->toBeFalse("V30 (2) search={$search}: the CEO is offered")
                ->and(in_array($this->office->id, $ids, true))->toBeFalse("V30 (2) search={$search}: the CEO's office is offered");
        }
    });
});

describe('V30 (3): the CEO\'s own complaint against HR', function () {
    it('goes to the Deputy alone with the wire value ceo_accused, shown as handled by the Deputy', function (string $case) {
        $accused = $case === 'hr staff' ? [v30Emp($this->w->hrStaff)] : [v30Dept($this->w->hrd)];
        $r = v30File($this->w->ceo, $accused, 'normal', ['Accept-Language' => 'en']);
        expect($r->status())->toBe(201, "V30 (3) {$case}: filing answered {$r->status()}");
        $id = (string) $r->json('data.id');
        expect(Complaint::query()->findOrFail($id)->level)->toBe(ComplaintLevel::CeoAccused);

        v30As($this->w->ceo);
        $own = $this->getJson("/api/v1/complaints/{$id}", ['Accept-Language' => 'en'])->assertOk();
        expect($own->json('data.level'))->toBe('ceo_accused')
            ->and(str_contains((string) $own->json('data.handled_by'), 'Deputy'))->toBeTrue('V30 (3): handled_by does not read as the Deputy: '.$own->json('data.handled_by'))
            ->and(stripos((string) $own->json('data.handled_by'), 'owner'))->toBeFalse();
        v30As($this->w->ceo);
        $ar = $this->getJson("/api/v1/complaints/{$id}", ['Accept-Language' => 'ar'])->assertOk();
        expect((string) $ar->json('data.handled_by'))->toBe(trans('complaints.channels.deputy_ceo', [], 'ar'), 'V30 (3): the Arabic label does not read as the Deputy');

        v30As($this->w->deputy);
        $this->getJson("/api/v1/complaints/{$id}")->assertOk();
        foreach (['hr' => $this->w->hr, 'admin' => $this->w->admin, 'hr staff' => $this->w->hrStaff, 'gm manager' => $this->w->gmManager] as $label => $other) {
            v30As($other);
            expect($this->getJson("/api/v1/complaints/{$id}")->status())->toBe(404, "V30 (3) {$case}: {$label} sees the CEO's complaint");
        }
    })->with(['hr staff', 'hr department']);
});

describe('V30 (4): complaints filed against the CEO before V30', function () {
    it('stay with the Deputy, visible and workable until closed; never the CEO, HR or a CEO delegate', function () {
        $c = v30LegacyAgainstCeo($this->w);
        v30As($this->w->deputy);
        $this->getJson("/api/v1/complaints/{$c->id}")->assertOk();
        v30As($this->w->deputy);
        expect($this->postJson("/api/v1/complaints/{$c->id}/messages", ['body' => 'متابعة'])->status())->toBeIn([200, 201]);
        foreach (['ceo' => $this->w->ceo, 'hr' => $this->w->hr, 'admin' => $this->w->admin, 'it manager' => $this->w->itManager] as $label => $other) {
            v30As($other);
            expect($this->getJson("/api/v1/complaints/{$c->id}")->status())->toBe(404, "V30 (4): {$label} sees a legacy complaint against the CEO");
        }
        v30As($this->w->deputy);
        $this->postJson("/api/v1/complaints/{$c->id}/close", ['closing_note' => 'تم'])->assertOk();
        expect($c->refresh()->status->value)->toBe('closed');
    });

    it('the complainant still sees its legacy complaint, handled by the Deputy', function () {
        $c = v30LegacyAgainstCeo($this->w);
        v30As($this->w->employee);
        $r = $this->getJson("/api/v1/complaints/{$c->id}", ['Accept-Language' => 'en'])->assertOk();
        expect(str_contains((string) $r->json('data.handled_by'), 'Deputy'))->toBeTrue();
    });
});

describe('V30 (5): nothing "owner" remains', function () {
    it('no route, role or complaint channel named owner', function () {
        $routes = collect(Route::getRoutes()->getRoutes())->map(fn ($r) => $r->uri().' '.($r->getName() ?? ''))->filter(fn (string $s) => stripos($s, 'owner') !== false)->values()->all();
        expect($routes)->toBe([])
            ->and(DB::table('roles')->where('name', 'owner')->exists())->toBeFalse()
            ->and(in_array('owner', array_map(fn ($c) => $c->value, ComplaintChannel::cases()), true))->toBeFalse()
            ->and(DB::table('settings')->where('key', 'ilike', '%owner%')->pluck('key')->all())->toBe([]);
    });

    it('no API text presents an owner role, channel or label (openapi, lang)', function () {
        $openapi = (string) file_get_contents(base_path('docs/openapi.json'));
        preg_match_all('/`owner`|\\\\"Owner\\\\"|notif(?:y|ies) the owners?|only the owner|owner delegations?|owner channel|the owners\b/i', $openapi, $m);
        expect(array_values(array_unique($m[0])))->toBe([], 'V30 (5): openapi still presents an owner role / label');
        foreach (['en', 'ar'] as $locale) {
            foreach (glob(lang_path("{$locale}/*.php")) ?: [] as $file) {
                $flat = json_encode(require $file, JSON_UNESCAPED_UNICODE);
                expect(preg_match('/\bowners?\b|المالك/iu', (string) $flat))->toBe(0, 'V30 (5): '.basename($file)." ({$locale}) still mentions the owner");
            }
        }
    });

    it('a legacy owner-channel delegation row never loads (not listed, not counted, gives no access)', function () {
        $delegate = CoreWorld::user($this->w->gm);
        $id = (string) Str::uuid();
        // Legacy rows predate the trigger that now refuses new owner rows: insert with the user triggers off.
        DB::statement('ALTER TABLE complaint_delegations DISABLE TRIGGER USER');
        DB::table('complaint_delegations')->insert([
            'id' => $id, 'channel' => 'owner', 'kind' => 'grant', 'delegator_user_id' => $this->w->ceo->id, 'delegate_user_id' => $delegate->id,
            'starts_on' => now()->toDateString(), 'ends_on' => now()->addDays(5)->toDateString(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::statement('ALTER TABLE complaint_delegations ENABLE TRIGGER USER');
        expect(ComplaintDelegation::query()->whereKey($id)->exists())->toBeFalse();
        foreach ([$this->w->ceo, $this->w->deputy] as $viewer) {
            v30As($viewer);
            $r = $this->getJson('/api/v1/complaint-delegations');
            expect($r->status())->toBeIn([200, 403])
                ->and(str_contains((string) $r->getContent(), $id))->toBeFalse('V30 (5): the owner row is listed');
        }
        $c = v30LegacyAgainstCeo($this->w);
        v30As($delegate);
        expect($this->getJson("/api/v1/complaints/{$c->id}")->status())->toBe(404);
    });
});

describe('V30 (decided 2026-11-24): an accused who LATER takes the CEO seat', function () {
    it('the complaint continues with the Deputy alone, hidden from the new CEO, a forward never moves it to the CEO, audited', function (string $level) {
        $c = CoreWorld::file($this->w->employee, [$this->w->colleague], ComplaintLevel::from($level));
        $levelChanges = DB::table('complaint_level_changes')->where('complaint_id', $c->id)->count();
        $accessLogs = DB::table('complaint_access_logs')->where('complaint_id', $c->id)->count();
        $audits = DB::table('audit_logs')->count();

        // The seat changes hands: the accused becomes the CEO.
        $this->w->ceo->removeRole('ceo');
        $this->w->colleague->assignRole('ceo');
        $newCeo = $this->w->colleague->fresh();

        $after = $c->refresh();
        expect($after->channel->value)->toBe('deputy_ceo', "V30 seat-later ({$level}): the complaint is not with the Deputy")
            ->and($after->status->value)->not->toBe('closed', "V30 seat-later ({$level}): the complaint was closed instead of continuing");
        v30As($this->w->deputy);
        expect($this->getJson("/api/v1/complaints/{$c->id}")->status())->toBe(200, "V30 seat-later ({$level}): the Deputy cannot see it");
        foreach (['new ceo' => $newCeo, 'former ceo' => $this->w->ceo, 'it manager' => $this->w->itManager, 'hr' => $this->w->hr, 'admin' => $this->w->admin] as $label => $other) {
            v30As($other);
            expect($this->getJson("/api/v1/complaints/{$c->id}")->status())->toBe(404, "V30 seat-later ({$level}): {$label} still sees it");
        }

        // A forward (by anyone who may still act) never moves it to the CEO.
        foreach ([$this->w->deputy, $this->w->itManager] as $actor) {
            v30As($actor);
            $this->postJson("/api/v1/complaints/{$c->id}/forward");
        }
        expect($c->refresh()->channel->value)->toBe('deputy_ceo', "V30 seat-later ({$level}): a forward moved it away from the Deputy");
        v30As($newCeo);
        expect($this->getJson("/api/v1/complaints/{$c->id}")->status())->toBe(404, "V30 seat-later ({$level}): the new CEO sees it after a forward");

        // Audited: the move is recorded (level / channel change, complaint access log or audit log).
        $recorded = DB::table('complaint_level_changes')->where('complaint_id', $c->id)->where('to_channel', 'deputy_ceo')->count() > 0
            && (DB::table('complaint_level_changes')->where('complaint_id', $c->id)->count() > $levelChanges
                || DB::table('complaint_access_logs')->where('complaint_id', $c->id)->count() > $accessLogs
                || DB::table('audit_logs')->count() > $audits);
        expect($recorded)->toBeTrue("V30 seat-later ({$level}): the move to the Deputy is not recorded");
    })->with(['normal', 'very_confidential']);
});

describe('V30 FULL review: bypass probes (2026-11-24)', function () {
    it('P-V30a: an open complaint against a department whose manager later becomes the CEO goes to the Deputy alone', function (string $level) {
        $c = CoreWorld::file($this->w->employee, [$this->w->ops], ComplaintLevel::from($level));
        $this->w->ops->update(['manager_employee_id' => $this->w->ceo->employee_id]); // the department becomes the CEO's office
        v30As($this->w->ceo);
        expect($this->getJson("/api/v1/complaints/{$c->id}")->status())->toBe(404, "P-V30a ({$level}): the CEO sees a complaint against its own office");
        v30As($this->w->deputy);
        expect($this->getJson("/api/v1/complaints/{$c->id}")->status())->toBe(200, "P-V30a ({$level}): the Deputy cannot handle it (stranded)")
            ->and($c->refresh()->channel->value)->toBe('deputy_ceo', "P-V30a ({$level}): the complaint is not with the Deputy");
    })->with(['normal', 'very_confidential']);

    it('P-V30e: the CEO made manager of a named department through PATCH departments moves its complaints to the Deputy alone', function (string $level) {
        $c = CoreWorld::file($this->w->employee, [$this->w->ops], ComplaintLevel::from($level));
        v30As($this->w->hr);
        $r = $this->patchJson("/api/v1/departments/{$this->w->ops->id}", ['manager_employee_id' => $this->w->ceo->employee_id]);
        expect($r->status())->toBe(200, 'setup: PATCH departments answered '.$r->status().' '.mb_substr((string) $r->getContent(), 0, 200));
        expect($c->refresh()->channel->value)->toBe('deputy_ceo', "P-V30e ({$level}): the complaint is not with the Deputy");
        v30As($this->w->ceo);
        expect($this->getJson("/api/v1/complaints/{$c->id}")->status())->toBe(404, "P-V30e ({$level}): the CEO sees it");
        v30As($this->w->deputy);
        expect($this->getJson("/api/v1/complaints/{$c->id}")->status())->toBe(200, "P-V30e ({$level}): the Deputy cannot handle it");
    })->with(['normal', 'very_confidential']);

    it('P-V30f: the manager of a named department who THEN takes the CEO seat: its complaints move to the Deputy alone', function (string $level) {
        $c = CoreWorld::file($this->w->employee, [$this->w->ops], ComplaintLevel::from($level));
        $this->w->ops->update(['manager_employee_id' => $this->w->opsWorker->employee_id]);
        $this->w->ceo->removeRole('ceo');
        $this->w->opsWorker->assignRole('ceo');
        expect($c->refresh()->channel->value)->toBe('deputy_ceo', "P-V30f ({$level}): the complaint is not with the Deputy");
        v30As($this->w->opsWorker);
        expect($this->getJson("/api/v1/complaints/{$c->id}")->status())->toBe(404, "P-V30f ({$level}): the new CEO sees a complaint against its department");
    })->with(['normal', 'very_confidential']);

    it('P-V30g: once with the Deputy it stays there: a later manager change or the CEO leaving the seat never moves it back', function (string $then) {
        $c = CoreWorld::file($this->w->employee, [$this->w->ops], ComplaintLevel::VeryConfidential);
        $this->w->ops->update(['manager_employee_id' => $this->w->ceo->employee_id]);
        expect($c->refresh()->channel->value)->toBe('deputy_ceo', 'setup: not with the Deputy');
        if ($then === 'manager replaced') {
            $this->w->ops->update(['manager_employee_id' => $this->w->opsWorker->employee_id]);
        } else {
            $this->w->ceo->removeRole('ceo');
            CoreWorld::user($this->w->gm, ['ceo']);
        }
        expect($c->refresh()->channel->value)->toBe('deputy_ceo', "P-V30g ({$then}): the complaint left the Deputy");
        v30As($this->w->ceo);
        expect($this->getJson("/api/v1/complaints/{$c->id}")->status())->toBe(404, "P-V30g ({$then}): the (former) CEO sees it");
        v30As($this->w->deputy);
        expect($this->getJson("/api/v1/complaints/{$c->id}")->status())->toBe(200, "P-V30g ({$then}): the Deputy lost it");
    })->with(['manager replaced', 'CEO leaves the seat']);

    it('P-V30b: the CEO cannot name themselves as the accused', function () {
        $before = v30Counts();
        $r = v30File($this->w->ceo, [v30Emp($this->w->ceo)]);
        expect($r->status())->toBe(422, 'P-V30b: the CEO naming themselves answered '.$r->status())
            ->and(v30Counts())->toBe($before);
    });

    it('P-V30c: an upper-case CEO id or office id is refused the same way', function () {
        foreach ([['type' => 'employee', 'id' => strtoupper((string) $this->w->ceo->employee_id)], ['type' => 'department', 'id' => strtoupper((string) $this->office->id)]] as $party) {
            $before = v30Counts();
            $r = v30File($this->w->employee, [$party]);
            expect($r->status())->toBe(422, "P-V30c {$party['type']}: answered {$r->status()}")
                ->and(v30Counts())->toBe($before);
        }
    });

    it('P-V30d: a disabled CEO account is still the CEO: naming it is refused', function () {
        $this->w->ceo->forceFill(['is_active' => false])->save();
        $r = v30File($this->w->employee, [v30Emp($this->w->ceo)]);
        expect($r->status())->toBe(422, 'P-V30d: naming a disabled CEO answered '.$r->status());
    });
});

describe('L-V30a re-verification: bypass probes (2026-11-24, second pass)', function () {
    it('P-V30h: the move is audited once, keeps the level, and repeated triggers add no rows', function (string $level) {
        $c = CoreWorld::file($this->w->employee, [$this->w->ops], ComplaintLevel::from($level));
        $this->w->ops->update(['manager_employee_id' => $this->w->ceo->employee_id]);

        $moves = fn () => DB::table('complaint_level_changes')->where('complaint_id', $c->id)->where('to_channel', 'deputy_ceo')->get();
        expect($moves())->toHaveCount(1, "P-V30h ({$level}): the move is not recorded exactly once");
        $row = $moves()->first();
        expect($row->reason)->toBe('ceo_became_manager', "P-V30h ({$level}): wrong reason")
            ->and($row->from_level)->toBe($level, "P-V30h ({$level}): from_level")
            ->and($row->to_level)->toBe($level, "P-V30h ({$level}): the level changed on the move")
            ->and($c->refresh()->level->value)->toBe($level, "P-V30h ({$level}): the complaint level changed");
        expect(DB::table('complaint_access_logs')->where('complaint_id', $c->id)->where('action', 'rerouted')->count())->toBe(1, "P-V30h ({$level}): no single rerouted access-log row");

        $changes = DB::table('complaint_level_changes')->where('complaint_id', $c->id)->count();
        $logs = DB::table('complaint_access_logs')->where('complaint_id', $c->id)->count();

        // Repeat every trigger: an unrelated save, the same manager again, the seat re-granted and re-synced,
        // the manager moved away and back.
        $this->w->ops->update(['name_en' => 'Operations renamed']);
        $this->w->ops->update(['manager_employee_id' => $this->w->ceo->employee_id]);
        $this->w->ceo->assignRole('ceo');
        $this->w->ceo->syncRoles(['ceo']);
        $this->w->ops->update(['manager_employee_id' => $this->w->opsWorker->employee_id]);
        $this->w->ops->update(['manager_employee_id' => $this->w->ceo->employee_id]);

        expect(DB::table('complaint_level_changes')->where('complaint_id', $c->id)->count())->toBe($changes, "P-V30h ({$level}): a repeated trigger added level-change rows")
            ->and(DB::table('complaint_access_logs')->where('complaint_id', $c->id)->count())->toBe($logs, "P-V30h ({$level}): a repeated trigger added access-log rows")
            ->and($c->refresh()->channel->value)->toBe('deputy_ceo', "P-V30h ({$level}): the complaint left the Deputy");
    })->with(['normal', 'confidential', 'very_confidential']);

    it('P-V30i: a closed complaint naming the department is left untouched when the CEO becomes its manager', function (string $level) {
        $c = CoreWorld::file($this->w->employee, [$this->w->ops], ComplaintLevel::from($level));
        $c->forceFill(['status' => 'closed', 'closed_at' => now()])->save();
        $channel = $c->refresh()->channel->value;
        $changes = DB::table('complaint_level_changes')->where('complaint_id', $c->id)->count();
        $logs = DB::table('complaint_access_logs')->where('complaint_id', $c->id)->count();

        $this->w->ops->update(['manager_employee_id' => $this->w->ceo->employee_id]);

        expect($c->refresh()->status->value)->toBe('closed', "P-V30i ({$level}): the closed complaint was reopened")
            ->and($c->channel->value)->toBe($channel, "P-V30i ({$level}): the closed complaint was moved")
            ->and(DB::table('complaint_level_changes')->where('complaint_id', $c->id)->count())->toBe($changes, "P-V30i ({$level}): a level-change row was added")
            ->and(DB::table('complaint_access_logs')->where('complaint_id', $c->id)->count())->toBe($logs, "P-V30i ({$level}): an access-log row was added");
    })->with(['normal', 'very_confidential']);

    it('P-V30j: the CEO made manager of the PARENT of a named department never strands its complaint', function (string $level) {
        $c = CoreWorld::file($this->w->employee, [$this->w->it], ComplaintLevel::from($level));
        $this->w->gm->update(['manager_employee_id' => $this->w->ceo->employee_id]);

        $handlers = 0;
        foreach ([$this->w->ceo, $this->w->deputy, $this->w->hr, $this->w->itManager, $this->w->gmManager] as $u) {
            v30As($u);
            $handlers += $this->getJson("/api/v1/complaints/{$c->id}")->status() === 200 ? 1 : 0;
        }
        expect($c->refresh()->status->value)->not->toBe('closed')
            ->and($handlers)->toBeGreaterThan(0, "P-V30j ({$level}): nobody can open the complaint (stranded)");
    })->with(['normal', 'very_confidential']);
});
