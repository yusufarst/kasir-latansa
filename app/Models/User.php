<?php

namespace App\Models;

use App\Enums\Role;
use App\Support\Permissions;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Laravel\Fortify\TwoFactorAuthenticatable;

/**
 * docs/03 §3.1. Sign-in by username; one role (BR-24).
 *
 * @property int $id
 * @property string $name
 * @property string $username
 * @property string $password
 * @property string $role
 * @property bool $is_active
 * @property bool $must_change_password
 * @property string|null $pin_hash
 * @property int $pin_failed_attempts
 * @property Carbon|null $pin_locked_until
 * @property Carbon|null $two_factor_confirmed_at
 * @property Carbon|null $last_login_at
 * @property int $version
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, TwoFactorAuthenticatable;

    protected $fillable = ['name', 'username', 'password', 'role', 'is_active', 'must_change_password'];

    protected $hidden = ['password', 'pin_hash', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_active' => 'boolean',
            'must_change_password' => 'boolean',
            'pin_locked_until' => 'datetime',
            'two_factor_confirmed_at' => 'datetime',
            'last_login_at' => 'datetime',
            'pin_failed_attempts' => 'integer',
            'version' => 'integer',
        ];
    }

    public function roleEnum(): Role
    {
        return Role::from($this->role);
    }

    public function isOwner(): bool
    {
        return $this->role === Role::Owner->value;
    }

    /** @return list<string> */
    public function permissions(): array
    {
        return Permissions::forUser($this);
    }

    public function outlets(): BelongsToMany
    {
        return $this->belongsToMany(Outlet::class, 'user_outlets');
    }

    /**
     * Outlets this user may act in (R1): every active outlet for an owner, otherwise the assigned
     * active ones.
     *
     * @return Collection<int, Outlet>
     */
    public function accessibleOutlets(): Collection
    {
        $query = $this->isOwner() ? Outlet::query() : $this->outlets()->getQuery();

        return $query->where('outlets.is_active', true)->orderBy('outlets.code')->get(['outlets.*']);
    }

    public function hasPin(): bool
    {
        return $this->pin_hash !== null;
    }
}
