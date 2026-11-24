<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Modules\Complaints\Enums\ComplaintChannel;
use Modules\Identity\Events\ProtectedRolesChanged;
use Modules\Identity\Models\User;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

/* V20: when a vacant CEO / Deputy CEO seat is filled, the new holder is told about the complaints that waited. */

beforeEach(function () {
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();
});

/** @return list<string> the complaint ids $user got a "needs attention" notice for */
function needsAttentionFor(User $user): array
{
    return DB::table('notifications')->where('notifiable_id', $user->id)->where('type', 'complaint_needs_attention')
        ->get()->map(fn ($row) => json_decode($row->data, true)['subject_id'])->sort()->values()->all();
}

it('tells a new CEO once about each complaint that waited for the seat, never about ones where they are a party', function () {
    $this->w->ceo->removeRole('ceo'); // the CEO seat is vacant
    $newCeo = CoreWorld::user($this->w->ops); // no role yet

    $waiting1 = CoreWorld::file($this->w->employee, [$this->w->hr]);
    $waiting2 = CoreWorld::file($this->w->colleague, [$this->w->hrStaff]);
    $againstNewCeo = CoreWorld::file($this->w->employee, [$newCeo, $this->w->admin]); // very confidential, the future CEO accused
    $ordinary = CoreWorld::file($this->w->employee, [$this->w->colleague]);              // the IT manager's
    expect([$waiting1->channel, $waiting2->channel, $againstNewCeo->channel])->each->toBe(ComplaintChannel::Ceo);

    $this->artisan('identity:grant-role', ['email' => $newCeo->email, 'role' => 'ceo'])->assertSuccessful();

    $told = needsAttentionFor($newCeo);
    expect($told)->toEqualCanonicalizing([$waiting1->id, $waiting2->id])
        ->and($told)->not->toContain($againstNewCeo->id)
        ->and($told)->not->toContain($ordinary->id);

    $row = DB::table('notifications')->where('notifiable_id', $newCeo->id)->first();
    expect($row->data)->not->toContain('Subject text')->not->toContain('Description text');

    // Idempotent: the event again sends nothing new.
    ProtectedRolesChanged::dispatch($newCeo->id, ['ceo'], [], null);
    expect(needsAttentionFor($newCeo))->toHaveCount(2);
});

it('tells a new Deputy CEO about the complaints against the CEO that waited, and nothing on other role changes', function () {
    $this->w->deputy->removeRole('deputy_ceo');
    $waiting = CoreWorld::legacyCeoComplaint($this->w->employee, $this->w->ceo); // filed before V30
    expect($waiting->channel)->toBe(ComplaintChannel::DeputyCeo);

    $newDeputy = CoreWorld::user($this->w->ops);
    ProtectedRolesChanged::dispatch($newDeputy->id, ['hr'], [], null); // not an executive seat: nothing
    expect(needsAttentionFor($newDeputy))->toBe([]);

    $this->artisan('identity:grant-role', ['email' => $newDeputy->email, 'role' => 'deputy_ceo'])->assertSuccessful();
    expect(needsAttentionFor($newDeputy))->toBe([$waiting->id]);
});
