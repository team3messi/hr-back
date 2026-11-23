<?php

declare(strict_types=1);

namespace Modules\Recruitment\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Identity\Models\User;
use Modules\Recruitment\Enums\CandidateNoteKind;

/**
 * A note on a candidate (R3): `interview` (HR and the hiring head) or `general` (HR only). Deleted by the purge (R7).
 *
 * @property string $id
 * @property string $candidate_id
 * @property string $author_user_id
 * @property CandidateNoteKind $kind
 * @property string $body
 * @property Carbon $created_at
 * @property-read User $author
 * @property-read Candidate $candidate
 */
#[Fillable(['candidate_id', 'author_user_id', 'kind', 'body'])]
final class CandidateNote extends Model
{
    use HasUuids;

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_user_id');
    }

    /** @return BelongsTo<Candidate, $this> */
    public function candidate(): BelongsTo
    {
        return $this->belongsTo(Candidate::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['kind' => CandidateNoteKind::class];
    }
}
