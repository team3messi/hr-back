<?php

declare(strict_types=1);

use Modules\Custody\Contracts\CustodyRegistry;
use Modules\Custody\Enums\CustodyStatus;

require_once __DIR__.'/CustodyFixtures.php';

beforeEach(function () {
    $this->w = w3CustodyWorld();
});

it('links a fault report to my own open custody or my department\'s shared custody (K10)', function () {
    $own = w3Custody($this->w->employee->employee);
    $shared = w3Custody($this->w->it);
    w3ActingAs($this->w->employee);

    foreach ([$own, $shared] as $record) {
        $this->postJson('/api/v1/fault-reports', ['item_text' => 'حاسبة', 'description' => 'لا تعمل', 'custody_record_id' => $record->id])
            ->assertCreated()->assertJsonPath('data.custody_record_id', $record->id);
    }
});

it('refuses someone else\'s custody, another department\'s, a closed one and a malformed id', function () {
    $colleagues = w3Custody($this->w->colleague->employee);
    $otherDept = w3Custody($this->w->ops);
    $closed = w3Custody($this->w->employee->employee);
    app(CustodyRegistry::class)->close($closed, CustodyStatus::Returned, null, null);
    w3ActingAs($this->w->employee);

    foreach ([$colleagues->id, $otherDept->id, $closed->id, '0195f3b0-0000-7000-8000-000000000000'] as $id) {
        $this->postJson('/api/v1/fault-reports', ['item_text' => 'حاسبة', 'description' => 'x', 'custody_record_id' => $id])
            ->assertUnprocessable()->assertJsonValidationErrors('custody_record_id');
    }

    $this->postJson('/api/v1/fault-reports', ['item_text' => 'حاسبة', 'description' => 'x', 'custody_record_id' => 'abc'])
        ->assertUnprocessable()->assertJsonValidationErrors('custody_record_id');
});

it('still accepts a report without custody', function () {
    w3ActingAs($this->w->employee);

    $this->postJson('/api/v1/fault-reports', ['item_text' => 'مكيف', 'description' => 'x'])->assertCreated()->assertJsonPath('data.custody_record_id', null);
});
