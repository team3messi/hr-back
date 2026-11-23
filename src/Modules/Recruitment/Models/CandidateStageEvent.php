<?php

declare(strict_types=1);

namespace Modules\Recruitment\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Recruitment\Enums\CandidateStage;

/**
 * One stage change of a candidate (history; kept by the purge as the anonymous record's stage dates, R7).
 *
 * @property string $id
 * @property string $candidate_id
 * @property CandidateStage|null $from_stage
 * @property CandidateStage $to_stage
 * @property string $actor_user_id
 * @property Carbon $occurred_at
 */
#[Fillable(['candidate_id', 'from_stage', 'to_stage', 'actor_user_id', 'occurred_at'])]
final class CandidateStageEvent extends Model
{
    use HasUuids;

    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['from_stage' => CandidateStage::class, 'to_stage' => CandidateStage::class, 'occurred_at' => 'datetime'];
    }
}
