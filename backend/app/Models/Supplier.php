<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Supplier extends Model
{
    use HasFactory;

    protected $fillable = [
        'code',
        'name',
        'contact_person',
        'phone',
        'email',
        'address',
        'npwp',
        'payment_terms_days',
        'bank_name',
        'bank_account_number',
        'bank_account_holder',
        'notes',
        'is_active',
        'version',
    ];

    protected $casts = [
        'payment_terms_days' => 'integer',
        'is_active' => 'boolean',
        'version' => 'integer',
    ];

    /**
     * @return HasMany<SupplierItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(SupplierItem::class);
    }

    /**
     * @return HasMany<PurchaseOrder, $this>
     */
    public function purchaseOrders(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class);
    }
}
