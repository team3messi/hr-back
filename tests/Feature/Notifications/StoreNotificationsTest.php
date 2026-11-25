<?php

declare(strict_types=1);

use Modules\Identity\Models\User;
use Modules\Store\Events\HandoverRecorded;
use Modules\Store\Events\ItemRequestReadyForHandover;
use Modules\Store\Events\StockBelowMinimum;
use Modules\Store\Models\Handover;
use Modules\Store\Models\ItemRequest;
use Modules\Store\Models\StoreItem;

require_once __DIR__.'/../Custody/CustodyFixtures.php';

beforeEach(function () {
    $this->w = custodyWorld();
    $this->w->employee->employee->update(['full_name_ar' => 'سارة علي', 'full_name_en' => 'Sara Ali']);
});

/** @return list<array<string, mixed>> */
function storeInboxOf(User $user): array
{
    return $user->notifications()->reorder()->orderBy('created_at')->orderBy('id')->get()->map(fn ($n) => $n->data)->all();
}

it('tells the storekeepers that an approved request is ready to hand over', function () {
    $this->w->storekeeper->update(['locale' => 'en']);
    $request = ItemRequest::factory()->create(['employee_id' => $this->w->employee->employee_id]);

    event(new ItemRequestReadyForHandover($request->id));

    expect(storeInboxOf($this->w->storekeeper)[0])->toMatchArray([
        'kind' => 'store.ready_for_handover',
        'body' => 'The item request of Sara Ali is approved and ready to hand over.',
        'url_path' => "/store/requests/{$request->id}",
    ])
        ->and(storeInboxOf($this->w->admin))->toBe([]);
});

it('asks the receiver to acknowledge a handover, and tells the requester when different', function () {
    $request = ItemRequest::factory()->create(['employee_id' => $this->w->employee->employee_id]);
    $handover = Handover::factory()->create([
        'item_request_id' => $request->id,
        'recipient_type' => 'department', 'recipient_employee_id' => null, 'recipient_department_id' => $this->w->it->id,
        'received_by_employee_id' => $this->w->manager->employee_id,
    ]);

    event(new HandoverRecorded($handover->id));

    expect(array_column(storeInboxOf($this->w->manager), 'kind'))->toBe(['store.handover_recorded'])
        ->and(storeInboxOf($this->w->manager)[0]['body'])->toContain($handover->number)
        ->and(array_column(storeInboxOf($this->w->employee), 'kind'))->toBe(['store.handover_recorded'])
        ->and(storeInboxOf($this->w->employee)[0]['url_path'])->toBe("/store/handovers/{$handover->id}");
});

it('warns the storekeepers and HR about low stock', function () {
    $item = StoreItem::factory()->create(['name_ar' => 'ورق A4', 'name_en' => 'A4 paper']);
    $this->w->admin->update(['locale' => 'en']);

    event(new StockBelowMinimum($item->id, '4.000', '10.000'));

    expect(storeInboxOf($this->w->admin)[0]['body'])->toBe('Stock of A4 paper is 4 (minimum 10).')
        ->and(storeInboxOf($this->w->storekeeper)[0]['body'])->toBe('رصيد ورق A4 أصبح 4 (الحد الأدنى 10).')
        ->and(array_column(storeInboxOf($this->w->hr), 'kind'))->toBe(['store.stock_below_minimum']) // HR = old Administration
        ->and(storeInboxOf($this->w->deputy))->toBe([]);
});
