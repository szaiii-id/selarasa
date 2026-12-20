<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Product;

/**
 * Product list entry as seen by the inventory role.
 *
 * Inventory never receives `default_price`, an outlet `price` or a
 * valuation-derived field. Nested collections use their inventory-safe
 * resources as well (see ProductVariantInventoryResource).
 *
 * @mixin Product
 */
class ProductInventoryResource extends ProductResource {}
