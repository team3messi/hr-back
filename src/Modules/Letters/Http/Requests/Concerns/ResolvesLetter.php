<?php

declare(strict_types=1);

namespace Modules\Letters\Http\Requests\Concerns;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Identity\Models\User;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Resolves the route's letter / warning id in authorize() (before validation). A record the user may not see at all
 * answers 404 (a warning's existence is itself private); visible but not allowed for this action → 403.
 *
 * @template TModel of \Illuminate\Database\Eloquent\Model
 *
 * @mixin FormRequest
 */
trait ResolvesLetter
{
    /** @var TModel|null */
    private mixed $resolved = null;

    public function viewer(): User
    {
        $user = $this->user();

        if (! $user instanceof User) {
            throw new NotFoundHttpException;
        }

        return $user;
    }

    /**
     * @param  class-string<TModel>  $class
     * @param  callable(User, TModel): bool  $canSee
     * @param  callable(User, TModel): bool  $canAct
     */
    protected function authorizeLetter(string $class, string $parameter, callable $canSee, callable $canAct): bool
    {
        $id = $this->route($parameter);
        $model = is_string($id) ? $class::query()->find($id) : null;

        if (! $model instanceof $class || ! $canSee($this->viewer(), $model)) {
            throw new NotFoundHttpException;
        }

        $this->resolved = $model;

        return $canAct($this->viewer(), $model);
    }

    /** @return TModel */
    protected function resolvedLetter(): mixed
    {
        if ($this->resolved === null) {
            throw new NotFoundHttpException;
        }

        return $this->resolved;
    }
}
