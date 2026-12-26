<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\OutletPrinter;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin OutletPrinter
 */
class OutletPrinterResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'outlet_id' => (int) $this->outlet_id,
            'name' => $this->name,
            'connection_type' => $this->connection_type,
            'host' => $this->host,
            'port' => $this->port === null ? null : (int) $this->port,
            'usb_path' => $this->usb_path,
            'chars_per_line' => (int) $this->chars_per_line,
            'supports_cash_drawer' => (bool) $this->supports_cash_drawer,
            'is_active' => (bool) $this->is_active,
            'version' => (int) $this->version,
            'updated_by' => $this->updated_by,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
