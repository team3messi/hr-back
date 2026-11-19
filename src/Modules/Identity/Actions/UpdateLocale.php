<?php

declare(strict_types=1);

namespace Modules\Identity\Actions;

use Modules\Identity\Models\User;

/** E7: the user's language for emails and notifications. */
final class UpdateLocale
{
    public function handle(User $user, string $locale): User
    {
        $user->forceFill(['locale' => $locale])->save();

        return $user;
    }
}
