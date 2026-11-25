<?php

declare(strict_types=1);

namespace Modules\Identity\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Models\User;
use Modules\Identity\Services\EmailChange;
use Modules\Shared\Services\MailSwitch;

/**
 * G-41 / decision (e): the ONLY way to change the login email of a ceo / deputy_ceo / hr / system_admin account (any
 * account works). Same flow as the API: the old address is told, the change waits for the new address to confirm;
 * audited (via=console); a confirmed sensitive change notifies the CEO and the Deputy CEO. With email switched off the
 * change applies at once (EmailChange::request).
 */
final class ChangeEmailCommand extends Command
{
    protected $signature = 'identity:change-email {email : The account\'s current e-mail} {new : The new e-mail}';

    protected $description = 'Start a login-email change on the server (the new address must confirm); audited';

    public function handle(EmailChange $emailChange): int
    {
        $user = User::query()->whereRaw('lower(email) = ?', [mb_strtolower(trim((string) $this->argument('email')))])->first();
        $new = (string) $this->argument('new');

        if (! $user instanceof User) {
            $this->error('No account with that e-mail.');

            return self::FAILURE;
        }

        if (Validator::make(['email' => $new], ['email' => ['required', 'email', 'max:255']])->fails()) {
            $this->error('The new e-mail is not valid.');

            return self::FAILURE;
        }

        try {
            $emailChange->request($user, $new, 'console');
        } catch (ValidationException $e) {
            $this->error((string) $e->validator->errors()->first());

            return self::FAILURE;
        }

        $this->info(MailSwitch::enabled()
            ? "A confirmation link was sent to {$new}; {$user->email} was told. The change applies once confirmed."
            : "Email is switched off (MAIL_ENABLED=false): the login email is now {$new} and the account was signed out everywhere.");

        return self::SUCCESS;
    }
}
