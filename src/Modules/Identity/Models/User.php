<?php

declare(strict_types=1);

namespace Modules\Identity\Models;

use Carbon\CarbonInterface;
use Database\Factories\UserFactory;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;
use Modules\Employees\Models\Employee;
use Modules\Shared\Concerns\Auditable;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;
use Modules\Shared\Services\MailSwitch;
use Spatie\Permission\Traits\HasRoles;

/**
 * Login account. Linked 1-to-1 to an Employee (HR record); system_admin accounts may have none.
 * When linked, the email is kept in sync with the employee's email.
 *
 * @property string $id
 * @property string|null $employee_id
 * @property string $name
 * @property string|null $email
 * @property string $locale ar | en (E7): language of emails and notifications
 * @property string $password
 * @property bool $must_change_password V36: always false (kept for the API's deprecated field)
 * @property bool $is_active
 * @property Carbon|null $last_login_at
 * @property string|null $pending_email G-41: a requested new login email, live only after the new address confirms
 * @property string|null $pending_email_token_hash sha256 of the one-time confirmation token
 * @property Carbon|null $pending_email_expires_at
 * @property Carbon|null $email_changed_at G-41: reset links are blocked for 72 h after a confirmed change
 * @property Carbon|null $password_changed_at L-A3: every password write (change, reset, temporary, rotation); older signed links are refused
 * @property-read Employee|null $employee
 */
#[Fillable(['employee_id', 'name', 'email', 'locale', 'password', 'must_change_password', 'is_active', 'last_login_at',
    'pending_email', 'pending_email_token_hash', 'pending_email_expires_at', 'email_changed_at'])]
#[Hidden(['password', 'pending_email_token_hash'])]
#[UseFactory(UserFactory::class)]
final class User extends Authenticatable implements HasLocalePreference
{
    use Auditable;
    use HasApiTokens;

    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use HasRoles;
    use HasUuids;
    use Notifiable;

    /** Spatie roles/permissions are checked against the default guard for token requests too. */
    protected string $guard_name = 'web';

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** E7: Laravel mail and notifications are sent in this language. */
    /**
     * The reset-link email (Laravel's ResetPassword): never when email is off (MAIL_ENABLED=false); otherwise sent only
     * after the surrounding transaction commits, and a mail failure is reported, never thrown: it can't roll back or
     * fail the action that asked for the link (a role grant, an HR reset).
     *
     * @param  string  $token
     */
    public function sendPasswordResetNotification($token): void
    {
        if (! MailSwitch::enabled()) {
            return;
        }

        DB::afterCommit(function () use ($token): void {
            rescue(fn () => $this->notify(new ResetPassword($token)), report: true);
        });
    }

    public function preferredLocale(): string
    {
        $locale = $this->locale ?? null;

        return is_string($locale) && in_array($locale, config()->array('hr.supported_locales'), true)
            ? $locale
            : config()->string('hr.default_locale');
    }

    /** @return HasMany<RefreshToken, $this> */
    public function refreshTokens(): HasMany
    {
        return $this->hasMany(RefreshToken::class);
    }

    /** @return list<string> */
    public function auditExcluded(): array
    {
        return ['last_login_at', 'pending_email_token_hash']; // G-41: the confirmation token never reaches the audit log
    }

    /**
     * Whether the holder ever set a password of their own (change password, or the emailed reset link), optionally
     * after $since. Read from the audit log (rows are never deleted); passwords given by someone else (a new account,
     * a temporary / approved-reset password, a rotation) don't count. V36 / H-01: replaces must_change_password.
     */
    public function hasSetOwnPassword(?CarbonInterface $since = null): bool
    {
        return AuditLog::query()
            ->where('subject_id', $this->id)
            ->whereIn('action', [AuditAction::PasswordChanged, AuditAction::PasswordReset])
            ->when($since !== null, fn ($query) => $query->where('occurred_at', '>', $since))
            ->exists();
    }

    /** L-A3: EVERY password write stamps password_changed_at (change, reset link, temporary / approved reset, rotation). */
    protected static function booted(): void
    {
        self::saving(function (self $user): void {
            if ($user->isDirty('password')) {
                $user->password_changed_at = now();
            }
        });
    }

    /**
     * G-24: emails (login and pending) are stored trimmed and lower-cased: a case variant is the same address.
     *
     * @return Attribute<string|null, string|null>
     */
    protected function email(): Attribute
    {
        return Attribute::set(fn (?string $value): ?string => $value === null ? null : Str::lower(trim($value)));
    }

    /** @return Attribute<string|null, string|null> */
    protected function pendingEmail(): Attribute
    {
        return Attribute::set(fn (?string $value): ?string => $value === null ? null : Str::lower(trim($value)));
    }

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'password_changed_at' => 'datetime',
            'must_change_password' => 'boolean',
            'is_active' => 'boolean',
            'last_login_at' => 'datetime',
            'pending_email_expires_at' => 'datetime',
            'email_changed_at' => 'datetime',
        ];
    }
}
