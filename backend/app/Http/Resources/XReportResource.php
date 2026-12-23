<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\Shift\XReportResult;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Live X-Report: point-in-time summary plus handover segments, never cached
 * in the SPA after the dialog closes.
 *
 * @mixin XReportResult
 */
class XReportResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'shift_id' => (int) $this->shift->id,
            'outlet_id' => (int) $this->shift->outlet_id,
            'generated_at' => $this->generatedAt,
            'status' => $this->shift->status,
            'reconciliation_status' => $this->shift->reconciliation_status,
            ...$this->summary->toArray(),
            'handover_segments' => $this->handoverSegments,
        ];
    }
}
