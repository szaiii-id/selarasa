export type StockTransferStatus = 'draft' | 'in_transit' | 'received' | 'cancelled';

export type DiscrepancyResolution = 'transit_loss' | 'return_to_source';

export type DiscrepancyReason =
  | 'damaged_in_transit'
  | 'spoilage'
  | 'short_shipped'
  | 'lost'
  | 'other';

export type TransferDirection = 'all' | 'outgoing' | 'incoming';

export interface TransferOutlet {
  id: number;
  code: string;
  name: string;
  timezone: string;
}

export interface TransferUnit {
  id: number;
  code: string;
  name: string;
}

export interface TransferMaterial {
  id: number;
  sku: string;
  name: string;
  base_unit_id: number | null;
  is_active: boolean;
  is_deleted: boolean;
}

export interface StockTransferItem {
  id: number;
  stock_transfer_id: number;
  raw_material_id: number;
  base_unit_id: number | null;
  base_unit: TransferUnit | null;
  sent_qty: string;
  input_unit_id: number | null;
  input_qty: string | null;
  received_qty: string | null;
  shortage_qty: string | null;
  discrepancy_reason: DiscrepancyReason | null;
  out_movement_id: number | null;
  in_movement_id: number | null;
  return_movement_id: number | null;
  raw_material: TransferMaterial | null;
  unit_cost_snapshot?: string | null;
  line_value?: string | null;
  received_value?: string | null;
  discrepancy_value?: string | null;
  is_unvalued?: boolean;
  cost_source?: string | null;
}

export interface StockTransferEvent {
  id: number;
  stock_transfer_id: number;
  event_type: string;
  actor_id: string;
  actor: { id: string; name: string } | null;
  payload: Record<string, unknown>;
  created_at: string;
}

export interface StockTransfer {
  id: number;
  transfer_number: string;
  source_outlet_id: number;
  destination_outlet_id: number;
  source_outlet: TransferOutlet | null;
  destination_outlet: TransferOutlet | null;
  status: StockTransferStatus;
  discrepancy_resolution: DiscrepancyResolution | null;
  notes: string | null;
  discrepancy_notes: string | null;
  cancel_reason: string | null;
  created_by: string;
  dispatched_by: string | null;
  dispatched_at: string | null;
  received_by: string | null;
  received_at: string | null;
  cancelled_by: string | null;
  cancelled_at: string | null;
  version: number;
  in_transit_age_hours: number | null;
  is_overdue_24h: boolean;
  is_critical_48h: boolean;
  created_at: string | null;
  updated_at: string | null;
  items?: StockTransferItem[];
  events?: StockTransferEvent[];
}

export interface StockTransferPaginationMeta {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

export interface StockTransferListResponse {
  data: StockTransfer[];
  meta: StockTransferPaginationMeta;
}

export interface StockTransferResponse {
  message?: string;
  data: StockTransfer;
}

export interface StockTransferListFilters {
  page?: number;
  per_page?: number;
  direction?: TransferDirection;
  status?: StockTransferStatus | '';
  search?: string;
  date_from?: string;
  date_to?: string;
}

export interface StockTransferItemPayload {
  raw_material_id: number;
  sent_qty?: string;
  input_unit_id?: number;
  input_qty?: string;
}

export interface StockTransferCreatePayload {
  destination_outlet_id: number;
  notes?: string | null;
  items: StockTransferItemPayload[];
}

export interface StockTransferReceiveItemPayload {
  raw_material_id: number;
  received_qty: string;
  discrepancy_reason?: DiscrepancyReason | null;
}

export interface StockTransferReceivePayload {
  version: number;
  items: StockTransferReceiveItemPayload[];
  discrepancy_resolution?: DiscrepancyResolution | null;
  discrepancy_notes?: string | null;
}
