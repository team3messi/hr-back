<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Custody\Models\CustodyRecord;
use Modules\Custody\Models\CustodyWriteOff;

/**
 * @extends Factory<CustodyWriteOff>
 */
class CustodyWriteOffFactory extends Factory
{
    protected $model = CustodyWriteOff::class;

    public function definition(): array
    {
        return [
            'custody_record_id' => CustodyRecord::factory(),
            'item_id' => fn (array $a): string => CustodyRecord::query()->whereKey($a['custody_record_id'])->firstOrFail()->item_id,
            'quantity' => '1',
            'reason' => 'Lost',
            'approved_by_user_id' => null,
            'occurred_at' => now(),
            'stock_movement_id' => null,
        ];
    }
}
