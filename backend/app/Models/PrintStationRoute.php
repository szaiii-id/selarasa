<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Routes a print station/document type (and optionally a product category for
 * KOT splitting) to one outlet printer.
 *
 * @property int $id
 * @property int $outlet_id
 * @property string $station_key
 * @property string $name
 * @property string $document_type
 * @property int|null $product_category_id
 * @property int $printer_id
 * @property bool $is_active
 * @property int $version
 * @property string|null $updated_by
 */
class PrintStationRoute extends Model
{
    use HasFactory;

    public const DOCUMENT_RECEIPT = 'receipt';

    public const DOCUMENT_KOT = 'kot';

    public const DOCUMENT_PROFORMA = 'proforma';

    public const DOCUMENT_VOID = 'void';

    public const DOCUMENT_SHIFT_REPORT = 'shift_report';

    public const DOCUMENT_TYPES = [
        self::DOCUMENT_RECEIPT,
        self::DOCUMENT_KOT,
        self::DOCUMENT_PROFORMA,
        self::DOCUMENT_VOID,
        self::DOCUMENT_SHIFT_REPORT,
    ];

    protected $fillable = [
        'outlet_id',
        'station_key',
        'name',
        'document_type',
        'product_category_id',
        'printer_id',
        'is_active',
        'version',
        'updated_by',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'product_category_id' => 'integer',
        'printer_id' => 'integer',
        'is_active' => 'boolean',
        'version' => 'integer',
    ];

    /**
     * @return BelongsTo<Outlet, $this>
     */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    /**
     * @return BelongsTo<OutletPrinter, $this>
     */
    public function printer(): BelongsTo
    {
        return $this->belongsTo(OutletPrinter::class, 'printer_id');
    }

    /**
     * @return BelongsTo<ProductCategory, $this>
     */
    public function productCategory(): BelongsTo
    {
        return $this->belongsTo(ProductCategory::class);
    }
}
