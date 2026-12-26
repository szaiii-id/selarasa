<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OutletTransferSequence extends Model
{
    protected $table = 'outlet_transfer_sequences';

    protected $fillable = [
        'outlet_id',
        'business_date',
        'last_sequence',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'last_sequence' => 'integer',
    ];
}
