<?php

declare(strict_types=1);

namespace Modules\Complaints\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * After closing, the handler may disclose the OUTCOME (status + closing note only) to chosen accused people and/or
 * the accused's manager. Append-only.
 *
 * @property string $id
 * @property string $complaint_id
 * @property string $employee_id
 * @property string|null $disclosed_by_user_id
 * @property Carbon $disclosed_at
 */
#[Fillable(['complaint_id', 'employee_id', 'disclosed_by_user_id', 'disclosed_at'])]
final class ComplaintDisclosure extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected function casts(): array
    {
        return ['disclosed_at' => 'datetime'];
    }
}
