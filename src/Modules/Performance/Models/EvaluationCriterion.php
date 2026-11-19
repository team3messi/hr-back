<?php

declare(strict_types=1);

namespace Modules\Performance\Models;

use Database\Factories\EvaluationCriterionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Shared\Concerns\Auditable;

/**
 * An evaluation criterion (M4: 5 seeded, editable by performance.manage). Changes apply to future cycles only: each
 * cycle snapshots the active criteria when its forms open. Audited (it holds no personal data).
 *
 * @property string $id
 * @property string $code
 * @property string $name_ar
 * @property string|null $name_en
 * @property int $position
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['code', 'name_ar', 'name_en', 'position', 'is_active'])]
#[UseFactory(EvaluationCriterionFactory::class)]
final class EvaluationCriterion extends Model
{
    use Auditable;

    /** @use HasFactory<EvaluationCriterionFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'evaluation_criteria';

    public function translatedName(): string
    {
        return app()->getLocale() === 'en' && is_string($this->name_en) && $this->name_en !== '' ? $this->name_en : $this->name_ar;
    }

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'is_active' => 'boolean',
        ];
    }
}
