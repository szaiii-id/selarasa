/**
 * Kitchen Display System contracts shared by POS and Back Office
 * (PRD-SR-KDS-001 v1.1). All KDS payloads are deliberately zero-money.
 */

export type KdsStationRole = 'kitchen' | 'bar' | 'checker';

export type KdsLinkedPrinter = {
  id: number;
  name: string;
  connection_type: 'network' | 'usb';
  supports_cash_drawer: boolean;
  is_active: boolean;
};

export interface KdsStation {
  id: number;
  outlet_id: number;
  code: string;
  name: string;
  role: KdsStationRole;
  linked_printer_id: number | null;
  linked_printer?: KdsLinkedPrinter | null;
  warning_minutes: number;
  overdue_minutes: number;
  recall_window_minutes: number;
  sound_enabled: boolean;
  is_default_for_role: boolean;
  is_active: boolean;
  active_tickets_count?: number;
  version: number;
  created_at: string | null;
  updated_at: string | null;
}

export interface KdsStationPayload {
  code: string;
  name: string;
  role: KdsStationRole;
  linked_printer_id?: number | null;
  warning_minutes?: number;
  overdue_minutes?: number;
  recall_window_minutes?: number;
  sound_enabled?: boolean;
  is_default_for_role?: boolean;
  is_active?: boolean;
  expected_version?: number;
}

export interface KdsStationRoute {
  id: number;
  outlet_id: number;
  scope_type: 'category' | 'product';
  category_id: number | null;
  product_id: number | null;
  station_id: number;
  station?: {
    id: number;
    name: string;
    code: string;
    role: KdsStationRole;
    is_active: boolean;
  } | null;
  product_category?: { id: number; name: string } | null;
  product?: { id: number; name: string; sku: string } | null;
  created_at: string | null;
  updated_at: string | null;
}

export interface KdsStationRoutePayload {
  scope_type: 'category' | 'product';
  category_id?: number;
  product_id?: number;
  station_id: number;
}

export type KdsTicketSourceType = 'open_bill_round' | 'direct_order';

export type KdsTicketStatus = 'new' | 'in_progress' | 'ready' | 'bumped' | 'cancelled';

export type KdsTicketItemStatus = 'new' | 'in_progress' | 'ready' | 'cancelled';

export interface KdsTicketModifier {
  name: string;
  quantity: number;
}

export interface KdsTicketItem {
  id: number;
  kds_ticket_id: number;
  open_bill_item_id: number | null;
  order_item_id: number | null;
  product_name: string;
  variant_name: string | null;
  modifiers: KdsTicketModifier[];
  quantity: number;
  voided_qty: number;
  acked_void_qty: number;
  active_qty: number;
  notes: string | null;
  status: KdsTicketItemStatus;
  started_at: string | null;
  ready_at: string | null;
  last_void_reason: string | null;
  last_void_by_name: string | null;
  last_void_at: string | null;
}

export interface KdsTicketStation {
  id: number;
  code: string;
  name: string;
  role: KdsStationRole;
  warning_minutes: number;
  overdue_minutes: number;
  recall_window_minutes: number;
  sound_enabled: boolean;
}

export interface KdsTicket {
  id: number;
  outlet_id: number;
  station_id: number;
  station?: KdsTicketStation | null;
  source_type: KdsTicketSourceType;
  source_group_key: string;
  open_bill_id: number | null;
  order_id: number | null;
  round_no: number | null;
  ticket_number: string;
  table_label: string | null;
  guest_label: string | null;
  channel_name: string;
  status: KdsTicketStatus;
  recalled_count: number;
  started_at: string | null;
  ready_at: string | null;
  bumped_at: string | null;
  cancelled_at: string | null;
  recalled_at: string | null;
  bumped_by: string | null;
  version: number;
  elapsed_seconds: number;
  has_void_pending_ack: boolean;
  items: KdsTicketItem[];
  created_at: string | null;
  updated_at: string | null;
}

export interface KdsAllDayCount {
  product_name: string;
  variant_name: string | null;
  active_qty: number;
  ticket_ids: number[];
}

export interface KdsTicketsPayload {
  server_time: string;
  full_sync: boolean;
  tickets: KdsTicket[];
  removed_ticket_ids: number[];
  all_day_counts: KdsAllDayCount[];
}

export interface KdsExpoStationSummary {
  station_id: number;
  station_name: string | null;
  role: KdsStationRole | null;
  ticket_id: number;
  status: KdsTicketStatus;
  ticket_version: number;
  item_count: number;
  ready_count: number;
  has_void_pending_ack: boolean;
}

export type KdsExpoOverallStatus =
  | KdsTicketStatus
  | 'void_pending_ack';

export interface KdsExpoGroup {
  source_group_key: string;
  source_type: KdsTicketSourceType;
  open_bill_id: number | null;
  order_id: number | null;
  round_no: number | null;
  table_label: string | null;
  guest_label: string | null;
  channel_name: string;
  latest_ticket_number: string | null;
  overall_status: KdsExpoOverallStatus;
  has_void_pending_ack: boolean;
  stations: KdsExpoStationSummary[];
  tickets: KdsTicket[];
}

export interface KdsExpoPayload {
  server_time: string;
  groups: KdsExpoGroup[];
}

export interface KdsTicketListFilters {
  station_id?: number;
  scope?: 'active' | 'history';
  updated_after?: string;
  limit?: number;
}
