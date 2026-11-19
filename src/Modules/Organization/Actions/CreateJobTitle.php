<?php

declare(strict_types=1);

namespace Modules\Organization\Actions;

use Modules\Organization\Models\JobTitle;

final class CreateJobTitle
{
    /** @param  array<string, mixed>  $data  validated StoreJobTitleRequest data (is_active defaults to true) */
    public function handle(array $data): JobTitle
    {
        return JobTitle::query()->create([...['is_active' => true], ...$data]);
    }
}
