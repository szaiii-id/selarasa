<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\PrintJob;
use App\Models\PrintJobEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Print job snapshot plus preview document. `content_base64` is the rendered
 * ESC/POS byte stream the POS forwards to the local bridge.
 *
 * @mixin PrintJob
 */
class PrintJobResource extends JsonResource
{
    private bool $includeContent = true;

    public function withContent(bool $includeContent = true): self
    {
        $this->includeContent = $includeContent;

        return $this;
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'batch_id' => $this->batch_id,
            'outlet_id' => (int) $this->outlet_id,
            'printer_id' => $this->printer_id === null ? null : (int) $this->printer_id,
            'printer_name' => $this->printer_name_snapshot,
            'printer' => $this->whenLoaded('printer', fn (): ?array => $this->printer === null ? null : [
                'id' => (int) $this->printer->id,
                'name' => $this->printer->name,
                'connection_type' => $this->printer->connection_type,
                'host' => $this->printer->host,
                'port' => $this->printer->port === null ? null : (int) $this->printer->port,
                'usb_path' => $this->printer->usb_path,
                'chars_per_line' => (int) $this->printer->chars_per_line,
                'supports_cash_drawer' => (bool) $this->printer->supports_cash_drawer,
                'is_active' => (bool) $this->printer->is_active,
            ]),
            'station_key' => $this->station_key,
            'station_name' => $this->station_name_snapshot,
            'document_type' => $this->document_type,
            'reference_type' => $this->reference_type,
            'reference_id' => $this->reference_id === null ? null : (int) $this->reference_id,
            'reference_number' => $this->reference_number,
            'source_job_id' => $this->source_job_id === null ? null : (int) $this->source_job_id,
            'is_reprint' => (bool) $this->is_reprint,
            'copy_number' => (int) $this->copy_number,
            'reprint_reason' => $this->reprint_reason,
            'requested_by' => $this->requested_by,
            'approved_by' => $this->approved_by,
            'status' => $this->status,
            'chars_per_line' => (int) $this->chars_per_line,
            'preview' => $this->payload,
            'content_base64' => $this->when($this->includeContent, $this->content_base64),
            'content_sha256' => $this->content_sha256,
            'byte_length' => (int) $this->byte_length,
            'attempts' => (int) $this->attempts,
            'error_code' => $this->error_code,
            'error_message' => $this->error_message,
            'printed_at' => $this->printed_at?->toIso8601String(),
            'events' => $this->whenLoaded('events', fn (): array => $this->events
                ->map(fn (PrintJobEvent $event): array => (new PrintJobEventResource($event))->resolve($request))
                ->all()),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
