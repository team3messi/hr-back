<?php

declare(strict_types=1);

namespace Modules\Shared\Http\Resources;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Pagination\AbstractPaginator;
use Modules\Identity\Models\User;

/**
 * For resources with summary objects (Summaries): a list eager-loads the summary relations ONCE (no N+1); a single
 * resource loads what is missing. The class lists its relations in summaryRelations().
 */
trait LoadsSummaries
{
    /** @return list<string> */
    abstract protected static function summaryRelations(): array;

    /**
     * Laravel's collection() builds the list through this hook. Loading here, not in an override of collection(),
     * keeps the OpenAPI generator's typed list (`data` = this resource) instead of an untyped array.
     *
     * @param  mixed  $resource
     */
    protected static function newCollection($resource): AnonymousResourceCollection
    {
        $models = $resource instanceof AbstractPaginator ? $resource->getCollection() : $resource;

        if ($models instanceof EloquentCollection && $models->isNotEmpty()) {
            $models->loadMissing(static::summaryRelations());
        }

        return new AnonymousResourceCollection($resource, static::class);
    }

    protected function loadSummaries(): void
    {
        if ($this->resource instanceof Model) {
            $this->resource->loadMissing(static::summaryRelations());
        }
    }

    protected static function viewerOf(Request $request): ?User
    {
        $user = $request->user();

        return $user instanceof User ? $user : null;
    }
}
