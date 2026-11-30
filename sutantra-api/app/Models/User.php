<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name', 'email', 'phone', 'password', 'role', 'is_active', 'verification_code'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, HasApiTokens;

    public const ROLE_SUPER_ADMIN = 'SUPER_ADMIN';

    public const ROLE_ADMIN = 'ADMIN';

    public const ROLE_USER = 'USER';

    /**
     * The attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
        ];
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === self::ROLE_SUPER_ADMIN;
    }

    public function isAdmin(): bool
    {
        return in_array($this->role, [self::ROLE_ADMIN, self::ROLE_SUPER_ADMIN], true);
    }

    public function carts()
    {
        return $this->hasMany(Cart::class, 'user_id');
    }

    public function orders()
    {
        return $this->hasMany(Order::class, 'user_id');
    }

    public function addresses()
    {
        return $this->hasMany(UserAddress::class, 'user_id')->orderByDesc('is_default')->orderBy('id');
    }

    /**
     * Optional customer business profile. Application role stays on users.role;
     * this relationship only supplies the business identity.
     */
    public function customer()
    {
        return $this->hasOne(Customer::class, 'user_id');
    }

    /**
     * Optional employee business profile. Application role stays on users.role;
     * designation and employment status stay on the employee profile.
     */
    public function employee()
    {
        return $this->hasOne(Employee::class, 'user_id');
    }

    /**
     * Optional partner business profile. Ownership stays in profit_share_rules;
     * this relationship only supplies the business identity.
     */
    public function partner()
    {
        return $this->hasOne(Partner::class, 'user_id');
    }

    /**
     * Dynamic application roles. This is additive: users.role remains the
     * legacy account type used by existing modules and is never changed here.
     */
    public function appRoles()
    {
        return $this->belongsToMany(Role::class, 'user_roles')->withTimestamps();
    }

    /**
     * Replace this user's application-role assignments in one place so every
     * caller shares the same escalation guards. Callers own the transaction.
     *
     * @param  array<int, mixed>  $roleIds
     */
    public function syncAppRoles(array $roleIds, string $errorKey = 'role_ids'): void
    {
        $ids = array_values(array_unique(array_map('intval', $roleIds)));
        $roles = Role::whereIn('id', $ids)->get()->keyBy('id');
        $superAdminRole = Role::where('code', self::ROLE_SUPER_ADMIN)->first();
        $includesSuperAdmin = $superAdminRole !== null && $roles->has($superAdminRole->id);

        if ($includesSuperAdmin && $this->role !== self::ROLE_SUPER_ADMIN) {
            throw ValidationException::withMessages([
                $errorKey => ['Super Admin access cannot be granted by role assignment; change the account type instead.'],
            ]);
        }

        if ($this->role === self::ROLE_SUPER_ADMIN && $superAdminRole !== null && ! $includesSuperAdmin) {
            $remaining = self::where('role', self::ROLE_SUPER_ADMIN)->where('is_active', true)->count();

            if ($remaining <= 1) {
                throw ValidationException::withMessages([
                    $errorKey => ['At least one active Super Admin must keep the Super Admin role.'],
                ]);
            }
        }

        $this->appRoles()->sync($ids);
    }

    /**
     * Explicit backend permission check. Inactive roles and inactive
     * permissions never grant access. SUPER_ADMIN keeps its existing wildcard
     * behaviour so no current admin workflow is broken.
     */
    public function hasPermission(string $code): bool
    {
        if ($this->role === self::ROLE_SUPER_ADMIN) {
            return true;
        }

        if ($this->is_active === false) {
            return false;
        }

        return $this->appRoles()
            ->where('roles.is_active', true)
            ->whereHas('permissions', function ($permissions) use ($code): void {
                $permissions->where('permissions.code', $code)
                    ->where('permissions.is_active', true);
            })
            ->exists();
    }
}