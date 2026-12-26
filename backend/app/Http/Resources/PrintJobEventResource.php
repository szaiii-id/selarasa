<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\PrintJobEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PrintJobEvent
 */
class PrintJobEventResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'print_job_id' => (int) $this->print_job_id,
            'event_type' => $this->event_type,
            'actor_id' => $this->actor_id,
            'payload' => $this->payload,
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
