<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\OutletReconciliationSetting;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Per-outlet reconciliation thresholds. The approval threshold is not
 * sensitive: POS needs it to decide when to ask for supervisor credentials.
 *
 * @mixin OutletReconciliationSetting
 */
class OutletReconciliationSettingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'outlet_id' => $this->outlet_id,
            'cash_out_approval_threshold' => $this->cash_out_approval_threshold,
            'variance_note_threshold' => $this->variance_note_threshold,
            'blind_close_enabled' => (bool) $this->blind_close_enabled,
            'enforce_cash_out_balance_guard' => (bool) $this->enforce_cash_out_balance_guard,
            'version' => $this->version,
            'updated_by' => $this->updated_by,
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
