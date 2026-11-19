<?php

declare(strict_types=1);

namespace Modules\Workflow\Models;

use Database\Factories\ApprovalChainFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Modules\Shared\Concerns\Auditable;
use Modules\Workflow\Enums\RequestType;

/**
 * Approval chain template for one request type, edited by Administration (D1). In-progress requests keep
 * the steps they were submitted with (snapshot in approval_instance_steps).
 *
 * @property string $id
 * @property RequestType $request_type
 * @property string $name_ar
 * @property string|null $name_en
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, ApprovalChainStep> $steps
 */
#[Fillable(['request_type', 'name_ar', 'name_en', 'is_active'])]
#[UseFactory(ApprovalChainFactory::class)]
final class ApprovalChain extends Model
{
    use Auditable;

    /** @use HasFactory<ApprovalChainFactory> */
    use HasFactory;

    use HasUuids;

    /** @return HasMany<ApprovalChainStep, $this> */
    public function steps(): HasMany
    {
        return $this->hasMany(ApprovalChainStep::class)->orderBy('position');
    }

    public function translatedName(): string
    {
        return app()->getLocale() === 'en' && is_string($this->name_en) && $this->name_en !== '' ? $this->name_en : $this->name_ar;
    }

    protected function casts(): array
    {
        return [
            'request_type' => RequestType::class,
            'is_active' => 'boolean',
        ];
    }
}
