<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\PaymentSettlementBatch;
use App\Models\PaymentSettlementLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PaymentSettlementBatch
 */
class PaymentSettlementBatchResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'outlet_id' => $this->outlet_id,
            'provider' => $this->provider,
            'settlement_date' => $this->settlement_date,
            'source_filename' => $this->source_filename,
            'file_sha256' => $this->file_sha256,
            'provider_gross_total' => $this->provider_gross_total,
            'provider_mdr_total' => $this->provider_mdr_total,
            'provider_net_total' => $this->provider_net_total,
            'matched_count' => (int) $this->matched_count,
            'mismatch_count' => (int) $this->mismatch_count,
            'uploaded_by_user_id' => $this->uploaded_by_user_id,
            'created_at' => $this->created_at?->toIso8601String(),
            'lines' => $this->whenLoaded('lines', fn (): array => $this->lines
                ->map(static fn (PaymentSettlementLine $line): array => [
                    'id' => $line->id,
                    'merchant_order_id' => $line->merchant_order_id,
                    'external_payment_id' => $line->external_payment_id,
                    'payment_intent_id' => $line->payment_intent_id,
                    'provider_gross_amount' => $line->provider_gross_amount,
                    'provider_mdr_amount' => $line->provider_mdr_amount,
                    'provider_net_amount' => $line->provider_net_amount,
                    'provider_settled_at' => $line->provider_settled_at?->toIso8601String(),
                    'match_status' => $line->match_status,
                    'resolved_at' => $line->resolved_at?->toIso8601String(),
                    'resolved_by_user_id' => $line->resolved_by_user_id,
                    'resolution_note' => $line->resolution_note,
                ])
                ->all()),
        ];
    }
}
