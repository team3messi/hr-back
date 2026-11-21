<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC (Phase 2), Complaints: G-18 (+ H-12), H-19 (P-B03). Tagged tests FAIL on d2b4500.
 */

use Illuminate\Support\Facades\DB;
use Modules\Complaints\Enums\ComplaintChannel;
use Modules\Complaints\Enums\ComplaintLevel;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->w = CoreWorld::build();
});

/*
 * G-18 (Low-Med) + H-12 (owner): "Send it to an eligible HR member; if none, a content-free alert to the Deputy."
 * Scenario: the only HR members (hr, admin = the HR director) work in IT; an IT employee files a complaint against the
 * IT manager (confidential, HR channel). Nobody may handle it (V22). Today the content-free "a complaint is waiting"
 * alert goes to the director, who sits under the accused manager: it tips off the accused's own team (with the id).
 * Safe: no alert to an ineligible HR member; with no eligible HR member, the Deputy CEO gets the content-free alert.
 * NOTE for the lead: tests/Feature/Complaints/Core/LevelAndRoutingTest.php ("keeps a confidential complaint waiting …
 * alerts the director content-free") encodes the OLD behaviour and must be updated together with this fix.
 */
it('G-18: the "unhandled complaint" alert never reaches an ineligible HR member and goes to the Deputy when nobody in HR is eligible', function () {
    $this->w->hr->employee?->update(['department_id' => $this->w->it->id]);
    $this->w->admin->employee?->update(['department_id' => $this->w->it->id]);

    $c = CoreWorld::file($this->w->employee, [$this->w->itManager]);
    expect($c->level)->toBe(ComplaintLevel::Confidential)->and($c->channel)->toBe(ComplaintChannel::Hr);

    $alerts = DB::table('notifications')->where('type', 'complaint_unhandled')->get();
    expect($alerts->pluck('notifiable_id')->all())->not->toContain($this->w->admin->id, 'G-18: the ineligible director was alerted')
        ->and($alerts->pluck('notifiable_id')->all())->toContain($this->w->deputy->id)
        ->and($alerts->firstWhere('notifiable_id', $this->w->deputy->id)?->data ?? '')->not->toContain('Subject text');
});

/*
 * H-19 (P-B03). Scenario: any employee (or the CEO / Deputy, who must not see normal-complaint counts) files a complaint
 * on day 1 (CMP-2026-0001) and another on day 30 (CMP-2026-0007): the gap reveals how many complaints, of every level,
 * were filed in between. Safe: the number is a random, non-sequential reference that reveals neither order nor volume.
 */
it('H-19: complaint numbers are random references, not a sequential counter', function () {
    // Robust form (a digits-only heuristic was flaky, ~2% of runs): 12 filings; no year/counter format; all unique; and
    // the filing order is not the sorted order of the numbers (a random reference is sorted by chance with p = 1/12!).
    $pairs = [[$this->w->employee, $this->w->colleague], [$this->w->colleague, $this->w->opsWorker], [$this->w->opsWorker, $this->w->colleague]];
    $numbers = [];
    for ($i = 0; $i < 12; $i++) {
        [$complainant, $accused] = $pairs[$i % 3];
        $numbers[] = CoreWorld::file($complainant, [$accused])->number;
    }

    foreach ($numbers as $number) {
        expect($number)->not->toMatch('/^CMP-\d{4}-\d+$/', 'H-19: the number is CMP-YYYY-<counter>');
    }
    $sorted = $numbers;
    sort($sorted, SORT_STRING);
    expect(array_unique($numbers))->toHaveCount(12, 'H-19: duplicate complaint numbers')
        ->and($numbers)->not->toBe($sorted, 'H-19: numbers follow the filing order (a counter)');
});
