<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Role;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use ValueError;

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
     * Get the stock movements performed by the user.
     */
    public function stockMovements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }
}
