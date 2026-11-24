<?php

declare(strict_types=1);

/*
 * POST rooms answers the room as stored: database defaults (is_active = true when not sent) are in the response.
 */

use Illuminate\Support\Facades\DB;

require_once dirname(__DIR__, 2).'/Security/Rooms/RoomsSupport.php';

it('answers is_active true for a room created without is_active (the database default)', function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $w = rmWorld();

    $r = rmCall($w->hr, 'POST', '/api/v1/rooms', ['department_id' => $w->it->id, 'name_ar' => 'غرفة الاختبار'])->assertCreated();

    expect($r->json('data.is_active'))->toBeTrue()
        ->and(DB::table('rooms')->where('id', $r->json('data.id'))->value('is_active'))->toBeTrue();
});
