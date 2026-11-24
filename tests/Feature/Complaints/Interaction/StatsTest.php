<?php

declare(strict_types=1);

use Database\Seeders\RolesAndPermissionsSeeder;
use Modules\Complaints\Actions\FileComplaint;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Enums\ComplaintPartyType;
use Modules\Identity\Enums\Role;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

require_once __DIR__.'/../Matrix/MatrixDataset.php';
require_once __DIR__.'/../Matrix/MatrixHelpers.php';

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->travelTo('2026-11-22 10:00:00');
    $this->org = cmxOrg();
    $this->u = $this->org['users'];
});

function cmxFileAgainst(array $u, ComplaintLevel $level, string $accused = 'X'): void
{
    if ($accused === 'CEO') {
        // V30: no new complaint against the CEO; one filed before V30 (still with the Deputy) is counted the same way.
        CoreWorld::legacyCeoComplaint($u['P'], $u['CEO']);

        return;
    }

    app(FileComplaint::class)->handle($u['P'], $level, [['type' => ComplaintPartyType::Employee, 'id' => (string) $u[$accused]->employee_id]], 'S', 'D');
}

it('counts confidential + very confidential complaints together, never normal or CEO-accused ones', function () {
    cmxFileAgainst($this->u, ComplaintLevel::Confidential);
    cmxFileAgainst($this->u, ComplaintLevel::Confidential);
    cmxFileAgainst($this->u, ComplaintLevel::VeryConfidential);
    cmxFileAgainst($this->u, ComplaintLevel::Normal);
    cmxFileAgainst($this->u, ComplaintLevel::Normal, 'CEO'); // ceo_accused

    cmxActingAs($this->u['DEP']);
    $this->getJson('/api/v1/complaints/stats/monthly?year=2026&month=11')
        ->assertOk()
        ->assertJsonPath('data.confidential', ['count' => 3, 'display' => '3'])
        ->assertJsonPath('data.overdue', ['count' => 0, 'display' => '0']);
    $this->getJson('/api/v1/complaints/stats/monthly?year=2026&month=10')->assertJsonPath('data.confidential.count', 0);
});

it('shows 1 and 2 as "<3"', function (int $complaints) {
    for ($i = 0; $i < $complaints; $i++) {
        cmxFileAgainst($this->u, ComplaintLevel::Confidential);
    }

    cmxActingAs($this->u['DEP']);
    $this->getJson('/api/v1/complaints/stats/monthly?year=2026&month=11')
        ->assertJsonPath('data.confidential', ['count' => null, 'display' => '<3']);
})->with([1, 2]);

it('counts overdue complaints of every level but those against the CEO, in the month the deadline passed', function () {
    cmxFileAgainst($this->u, ComplaintLevel::Normal);
    cmxFileAgainst($this->u, ComplaintLevel::Confidential);
    cmxFileAgainst($this->u, ComplaintLevel::VeryConfidential);
    cmxFileAgainst($this->u, ComplaintLevel::Normal, 'CEO'); // ceo_accused (the Deputy CEO handles it): never counted

    $this->travelTo('2027-01-15 10:00:00');
    cmxActingAs($this->u['DEP']);

    // 10 working days from 22 Nov 2026 fall in December 2026.
    $this->getJson('/api/v1/complaints/stats/monthly?year=2026&month=12')->assertJsonPath('data.overdue', ['count' => 3, 'display' => '3']);
    $this->getJson('/api/v1/complaints/stats/monthly?year=2026&month=11')->assertJsonPath('data.overdue.count', 0);
});

it('is for the Deputy CEO only (V4)', function (Role $role) {
    // One holder per executive seat (V20): the CEO case uses the organisation's CEO.
    cmxActingAs($role === Role::Ceo ? $this->u['CEO'] : cmxUser($this->org['departments']['D1'], $role));
    $this->getJson('/api/v1/complaints/stats/monthly?year=2026&month=11')->assertForbidden();
})->with(['hr' => [Role::Hr], 'ceo' => [Role::Ceo], 'system_admin' => [Role::SystemAdmin], 'storekeeper' => [Role::Storekeeper], 'employee' => [Role::Employee]]);

it('validates the period before anything else for the Deputy CEO, and requires authentication', function () {
    $this->getJson('/api/v1/complaints/stats/monthly?year=2026&month=11')->assertUnauthorized();
    cmxActingAs($this->u['DEP']);
    $this->getJson('/api/v1/complaints/stats/monthly?month=13')->assertUnprocessable()->assertJsonValidationErrors(['year', 'month']);
});

it('counts the dashboard only from what the user handles or filed', function () {
    cmxFileAgainst($this->u, ComplaintLevel::Normal);        // → M1
    cmxFileAgainst($this->u, ComplaintLevel::Confidential);  // → Admin & HR
    cmxFileAgainst($this->u, ComplaintLevel::VeryConfidential); // → CEO

    $expect = [
        'M1' => 1, 'H1' => 1, 'A1' => 1, 'DIR' => 1, 'CEO' => 1, 'CD' => 1,
        'P' => 0, 'X' => 0, 'Q' => 0, 'M2' => 0, 'DEP' => 0, 'SA' => 0,
    ];

    foreach ($expect as $key => $open) {
        cmxActingAs($this->u[$key]);
        $this->getJson('/api/v1/complaints/dashboard')->assertOk()->assertJsonPath('data.handling.open', $open);
    }

    cmxActingAs($this->u['P']);
    $this->getJson('/api/v1/complaints/dashboard')->assertJsonPath('data.mine', ['open' => 3, 'closed' => 0]);

    $this->travelTo('2027-01-15 10:00:00');
    cmxActingAs($this->u['CEO']);
    $this->getJson('/api/v1/complaints/dashboard')->assertJsonPath('data.handling.overdue', 1);
});
