<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\Role;
use App\Models\StockOpname;
use App\Models\StockOpnameEvent;
use App\Models\StockOpnameItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin StockOpname */
class StockOpnameResource extends JsonResource
{
    /**
     * Non-financial event payload keys visible to the inventory role.
     */
    private const INVENTORY_EVENT_PAYLOAD_KEYS = [
        'scope_type',
        'item_count',
        'is_blind_count',
        'cutoff_at',
        'refresh_count',
        'flagged_item_count',
        'variance_item_count',
        'changed_item_count',
        'reason',
        'version',
    ];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $role = $request->user()?->roleValue();
        $canViewValuation = in_array($role, [Role::Admin->value, Role::Manager->value], true);
        $isInventory = $role === Role::Inventory->value;
        $hideBlindCounts = $isInventory
            && $this->is_blind_count
            && $this->status === StockOpname::STATUS_IN_PROGRESS;

        $items = $this->whenLoaded('items', fn () => $this->items->map(
            function (StockOpnameItem $item) use ($canViewValuation, $hideBlindCounts): array {
                $row = [
                    'id' => $item->id,
                    'stock_opname_id' => $item->stock_opname_id,
                    'raw_material_id' => $item->raw_material_id,
                    'base_unit_id' => $item->base_unit_id,
                    'base_unit' => $item->relationLoaded('baseUnit') && $item->baseUnit !== null
                        ? [
                            'id' => $item->baseUnit->id,
                            'code' => $item->baseUnit->code,
                            'name' => $item->baseUnit->name,
                        ]
                        : null,
                    'counted_qty' => $item->counted_qty,
                    'input_unit_id' => $item->input_unit_id,
                    'input_qty' => $item->input_qty,
                    'reason_code' => $item->reason_code,
                    'notes' => $item->notes,
                    'stock_movement_id' => $item->stock_movement_id,
                    'counted_by' => $item->counted_by,
                    'counted_at' => $item->counted_at?->toIso8601String(),
                    'is_recount_flagged' => (bool) $item->is_recount_flagged,
                    'has_concurrent_movements' => (bool) $item->getAttribute('has_concurrent_movements'),
                    'raw_material' => $item->relationLoaded('rawMaterial') && $item->rawMaterial !== null
                        ? [
                            'id' => $item->rawMaterial->id,
                            'sku' => $item->rawMaterial->sku,
                            'name' => $item->rawMaterial->name,
                            'base_unit_id' => $item->rawMaterial->base_unit_id,
                            'is_active' => (bool) $item->rawMaterial->is_active,
                            'is_deleted' => $item->rawMaterial->trashed(),
                            'deleted_at' => $item->rawMaterial->deleted_at?->toIso8601String(),
                            'base_unit' => $item->rawMaterial->relationLoaded('baseUnit') && $item->rawMaterial->baseUnit !== null
                                ? [
                                    'id' => $item->rawMaterial->baseUnit->id,
                                    'code' => $item->rawMaterial->baseUnit->code,
                                    'name' => $item->rawMaterial->baseUnit->name,
                                ]
                                : null,
                        ]
                        : null,
                ];

                if (! $hideBlindCounts) {
                    $row['system_qty_snapshot'] = $item->system_qty_snapshot;
                    $row['variance_qty'] = $item->variance_qty;
                    $row['concurrent_movements_qty'] = $item->getAttribute('concurrent_movements_qty');
                }

                if ($canViewValuation) {
                    $row['wac_snapshot'] = $item->wac_snapshot;
                    $row['variance_value'] = $item->variance_value;
                }

                return $row;
            })->all());

        return [
            'id' => $this->id,
            'outlet_id' => $this->outlet_id,
            'opname_number' => $this->opname_number,
            'scope_type' => $this->scope_type,
            'scope_meta' => $this->scope_meta,
            'status' => $this->status,
            'is_blind_count' => (bool) $this->is_blind_count,
            'cutoff_at' => $this->cutoff_at?->toIso8601String(),
            'snapshot_refresh_count' => (int) $this->snapshot_refresh_count,
            'notes' => $this->notes,
            'rejection_reason' => $this->rejection_reason,
            'cancel_reason' => $this->cancel_reason,
            'created_by' => $this->created_by,
            'submitted_by' => $this->submitted_by,
            'approved_by' => $this->approved_by,
            'cancelled_by' => $this->cancelled_by,
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'posted_at' => $this->posted_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'version' => (int) $this->version,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),

            'items_count' => $this->relationLoaded('items') ? $this->items->count() : null,
            'counted_items_count' => $this->relationLoaded('items')
                ? $this->items->whereNotNull('counted_qty')->count()
                : null,
            'recount_items_count' => $this->relationLoaded('items')
                ? $this->items->where('is_recount_flagged', true)->count()
                : null,

            'items' => $items,
            'events' => $this->whenLoaded('events', fn () => $this->events->map(
                function (StockOpnameEvent $event) use ($canViewValuation): array {
                    $payload = $event->payload ?? [];
                    $visiblePayload = [];

                    if ($canViewValuation) {
                        $visiblePayload = $payload;
                    } else {
                        foreach (self::INVENTORY_EVENT_PAYLOAD_KEYS as $key) {
                            if (array_key_exists($key, $payload)) {
                                $visiblePayload[$key] = $payload[$key];
                            }
                        }
                    }

                    return [
                        'id' => (int) $event->id,
                        'stock_opname_id' => (int) $event->stock_opname_id,
                        'event_type' => $event->event_type,
                        'actor_id' => $event->actor_id,
                        'actor' => $event->relationLoaded('actor') && $event->actor !== null
                            ? ['id' => $event->actor->id, 'name' => $event->actor->name]
                            : null,
                        'payload' => $visiblePayload,
                        'created_at' => $event->created_at->toIso8601String(),
                    ];
                }
            )->all()),

            'created_by_user' => $this->whenLoaded('createdBy', fn () => $this->userPayload($this->createdBy)),
            'submitted_by_user' => $this->whenLoaded('submittedBy', fn () => $this->userPayload($this->submittedBy)),
            'approved_by_user' => $this->whenLoaded('approvedBy', fn () => $this->userPayload($this->approvedBy)),
            'cancelled_by_user' => $this->whenLoaded('cancelledBy', fn () => $this->userPayload($this->cancelledBy)),
        ];
    }

    /**
     * @return array{id: string, name: string, role: mixed}|null
     */
    private function userPayload(mixed $user): ?array
    {
        if ($user === null) {
            return null;
        }

        return [
            'id' => (string) $user->id,
            'name' => (string) $user->name,
            'role' => $user->role,
        ];
    }
}
