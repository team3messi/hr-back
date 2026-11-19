<?php

declare(strict_types=1);

namespace Modules\Organization\Actions;

use Modules\Organization\Models\JobTitle;

final class UpdateJobTitle
{
    /** @param  array<string, mixed>  $data  validated UpdateJobTitleRequest data */
    public function handle(JobTitle $jobTitle, array $data): JobTitle
    {
        $jobTitle->update($data);

        return $jobTitle;
    }
}
