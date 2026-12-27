export type RefundRestockStatus = 'pending_gateway' | 'posted' | 'deferred' | 'cancelled';

export interface RefundRestockSnapshot {
  raw_material_id: number;
  qty_base: string;
  stock_movement_id: number | null;
  unit_cost_snapshot?: string | null;
  total_cost?: string | null;
}

export interface RefundRestockItem {
  id: number;
  outlet_id: number;
  order_id: number;
  order_item_id: number;
  refund_id: number;
  restock_qty: string;
  status: RefundRestockStatus;
  deferred_reason: string | null;
  material_snapshots: RefundRestockSnapshot[];
  requested_by: string;
  posted_at: string | null;
  resolved_by: string | null;
  resolved_at: string | null;
  resolution_note: string | null;
  created_at: string | null;
  updated_at: string | null;
  order?: { id: number; order_number: string; status: string } | null;
  order_item?: { id: number; product_name: string; variant_name: string; quantity: number } | null;
  refund?: { id: number; uuid: string; status: string; provider: string; payment_method: string } | null;
  events?: Array<{
    id: number;
    event_type: string;
    actor_id: string | null;
    payload: Record<string, unknown>;
    created_at: string | null;
  }>;
}

export interface RefundRestockFilters {
  status?: RefundRestockStatus | '';
  order_id?: number | '';
  page?: number;
  per_page?: number;
}
