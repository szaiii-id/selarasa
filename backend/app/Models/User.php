<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Role;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use ValueError;

/**
 * @property string $id
 * @property string $name
 * @property string $username
 * @property string $password
 * @property string|null $pin_code
 * @property Role $role
 * @property bool $is_active
 */
class User extends Authenticatable
{
    use HasApiTokens, HasFactory, HasUuids, Notifiable;

    protected $table = 'users';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'name',
        'username',
        'password',
        'pin_code',
        'role',
        'is_active',
        'last_login_at',
        'last_login_ip',
    ];

    protected $hidden = [
        'password',
        'pin_code',
        'remember_token',
    ];

    protected $casts = [
        'password' => 'hashed',
        'is_active' => 'boolean',
        'last_login_at' => 'datetime',
        'role' => Role::class,
    ];

    /**
     * Resolve the role enum value safely.
     *
     * The enum cast throws a ValueError for legacy/malformed raw values
     * (e.g. "SUPERADMIN" or ""); those are treated as "no valid role".
     */
    public function roleValue(): ?string
    {
        try {
            $role = $this->getAttribute('role');
        } catch (ValueError) {
            return null;
        }

        return $role instanceof Role ? $role->value : null;
    }

    // ==========================================
    // RELATIONS
    // ==========================================

    /**
     * Get the shift sessions associated with the user.
     */
    public function cashierShifts(): HasMany
    {
        return $this->hasMany(CashierShift::class);
    }

    /**
     * Get the outlet assignments for this user.
     */
    public function userOutlets(): HasMany
    {
        return $this->hasMany(UserOutlet::class, 'user_id');
    }

    /**
     * Get the outlets this user is assigned to.
     */
    public function outlets(): BelongsToMany
    {
        return $this->belongsToMany(Outlet::class, 'user_outlets', 'user_id', 'outlet_id')
            ->withPivot('is_primary', 'assigned_by')
            ->withTimestamps();
    }

    /**
     * Whether the user has access to the given outlet.
     *
     * Admins always have global access.
     */
    public function hasOutletAccess(int $outletId): bool
    {
        if ($this->roleValue() === 'admin') {
            return true;
        }

        return $this->userOutlets()->where('outlet_id', $outletId)->exists();
    }
}
