<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Per-outlet, per-business-date opname number counter (atomic increment).
 *
 * Produces the sequence segment of OPN-{OUTLET_CODE}-{YYYYMMDD}-{SEQ}.
 */
class OutletOpnameSequence extends Model
{
    protected $table = 'outlet_opname_sequences';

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
