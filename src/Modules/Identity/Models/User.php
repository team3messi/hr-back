<?php

declare(strict_types=1);

namespace Modules\Identity\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\HasApiTokens;
use Modules\Employees\Models\Employee;
use Modules\Shared\Concerns\Auditable;
use Spatie\Permission\Traits\HasRoles;

/**
 * Login account. Linked 1-to-1 to an Employee (HR record); system_admin / owner accounts may have none.
 * When linked, the email is kept in sync with the employee's email.
 *
 * @property string $id
 * @property string|null $employee_id
 * @property string $name
 * @property string|null $email
 * @property string $password
 * @property bool $must_change_password
 * @property bool $is_active
 * @property Carbon|null $last_login_at
 * @property-read Employee|null $employee
 */
#[Fillable(['employee_id', 'name', 'email', 'password', 'must_change_password', 'is_active', 'last_login_at'])]
#[Hidden(['password'])]
#[UseFactory(UserFactory::class)]
final class User extends Authenticatable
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

    /** @return HasMany<RefreshToken, $this> */
    public function refreshTokens(): HasMany
    {
        return $this->hasMany(RefreshToken::class);
    }

    /** @return list<string> */
    public function auditExcluded(): array
    {
        return ['last_login_at'];
    }

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'must_change_password' => 'boolean',
            'is_active' => 'boolean',
            'last_login_at' => 'datetime',
        ];
    }
}
