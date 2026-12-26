export interface PaginationMeta {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

export interface PaginatedList<T> {
  data: T[];
  meta: PaginationMeta;
}

export interface SupplierItemLookup {
  id: number;
  supplier_id: number;
  raw_material_id: number;
  supplier_sku: string | null;
  purchase_unit_id: number | null;
  purchase_unit: { id: number; code: string; name: string } | null;
  conversion_factor: string;
  last_unit_price: string;
  min_order_qty: string | null;
  is_active: boolean;
  raw_material?: {
    id: number;
    sku: string;
    name: string;
    base_unit_id: number | null;
    base_unit: { id: number; code: string; name: string } | null;
    is_active: boolean;
    is_deleted: boolean;
  } | null;
}

export interface Supplier {
  id: number;
  code: string;
  name: string;
  contact_person: string | null;
  phone: string | null;
  email: string | null;
  is_active: boolean;
  version: number;
  created_at: string | null;
  updated_at: string | null;
  address?: string | null;
  npwp?: string | null;
  payment_terms_days?: number;
  bank_name?: string | null;
  bank_account_number?: string | null;
  bank_account_holder?: string | null;
  notes?: string | null;
  items?: SupplierItemLookup[];
}

export interface SupplierPayload {
  code?: string;
  name?: string;
  contact_person?: string | null;
  phone?: string | null;
  email?: string | null;
  address?: string | null;
  npwp?: string | null;
  payment_terms_days?: number;
  bank_name?: string | null;
  bank_account_number?: string | null;
  bank_account_holder?: string | null;
  notes?: string | null;
  is_active?: boolean;
  version?: number;
}

export interface SupplierItemPayload {
  raw_material_id: number;
  supplier_sku?: string | null;
  purchase_unit_id?: number | null;
  conversion_factor?: string;
  last_unit_price?: string;
  min_order_qty?: string | null;
  is_active?: boolean;
}

export type PurchaseOrderStatus =
  | 'draft'
  | 'issued'
  | 'partially_received'
  | 'received'
  | 'short_closed'
  | 'cancelled';

export interface PurchaseOrderItem {
  id: number;
  purchase_order_id: number;
  raw_material_id: number;
  supplier_sku_snapshot: string | null;
  purchase_unit_id: number | null;
  purchase_unit: { id: number; code: string; name: string } | null;
  base_unit_id: number | null;
  base_unit: { id: number; code: string; name: string } | null;
  conversion_factor_snapshot: string;
  ordered_input_qty: string;
  ordered_base_qty: string;
  received_input_qty: string;
  received_base_qty: string;
  rejected_input_qty: string;
  invoiced_input_qty: string;
  remaining_input_qty: string;
  remaining_base_qty: string;
  available_to_invoice_qty: string;
  notes: string | null;
  raw_material: {
    id: number;
    sku: string;
    name: string;
    base_unit_id: number | null;
    base_unit: { id: number; code: string; name: string } | null;
    is_active: boolean;
    is_deleted: boolean;
  } | null;
  unit_price_gross?: string;
  line_discount_total?: string;
  line_net_before_tax?: string;
  line_tax_amount?: string;
  line_total_gross?: string;
  line_capitalizable_cost_total?: string;
  posted_inventory_cost_total?: string;
}

export interface PurchaseOrderEvent {
  id: number;
  entity_type: string;
  entity_id: number;
  event_type: string;
  actor_id: string;
  payload: Record<string, unknown>;
  created_at: string;
}

export interface PurchaseOrder {
  id: number;
  po_number: string;
  outlet_id: number;
  supplier_id: number;
  supplier: {
    id: number;
    code: string;
    name: string;
    contact_person: string | null;
    phone: string | null;
    email: string | null;
    payment_terms_days?: number;
    is_active: boolean;
  } | null;
  status: PurchaseOrderStatus;
  order_date: string;
  expected_delivery_date: string | null;
  payment_terms_days_snapshot?: number;
  tax_treatment?: 'non_pkp_capitalize' | 'pkp_exclude_from_cost';
  tax_percent_snapshot?: string;
  is_tax_inclusive?: boolean;
  subtotal_gross?: string;
  discount_total?: string;
  dpp_total?: string;
  tax_total?: string;
  grand_total?: string;
  notes: string | null;
  cancel_reason: string | null;
  close_reason: string | null;
  created_by: string;
  created_by_user?: { id: string; name: string } | null;
  issued_by: string | null;
  issued_at: string | null;
  closed_by: string | null;
  closed_at: string | null;
  cancelled_by: string | null;
  cancelled_at: string | null;
  version: number;
  items?: PurchaseOrderItem[];
  events?: PurchaseOrderEvent[];
}

export interface PurchaseOrderItemPayload {
  id?: number;
  raw_material_id: number;
  purchase_unit_id?: number | null;
  conversion_factor?: string;
  ordered_input_qty: string;
  unit_price_gross: string;
  line_discount_total?: string;
  notes?: string | null;
}

export interface PurchaseOrderPayload {
  supplier_id?: number;
  order_date?: string;
  expected_delivery_date?: string | null;
  payment_terms_days_snapshot?: number;
  tax_treatment?: 'non_pkp_capitalize' | 'pkp_exclude_from_cost';
  tax_percent_snapshot?: string;
  is_tax_inclusive?: boolean;
  notes?: string | null;
  version?: number;
  items?: PurchaseOrderItemPayload[];
}

export type GoodsReceiptStatus = 'draft' | 'posted' | 'cancelled';

export interface GoodsReceiptItem {
  id: number;
  goods_receipt_id: number;
  purchase_order_item_id: number;
  raw_material_id: number;
  purchase_unit_id: number | null;
  purchase_unit: { id: number; code: string; name: string } | null;
  base_unit_id: number | null;
  base_unit: { id: number; code: string; name: string } | null;
  conversion_factor_snapshot: string;
  received_input_qty: string;
  received_base_qty: string;
  rejected_input_qty: string;
  reject_reason: string | null;
  reject_notes: string | null;
  stock_movement_id: number | null;
  raw_material: {
    id: number;
    sku: string;
    name: string;
    base_unit_id: number | null;
    base_unit: { id: number; code: string; name: string } | null;
    is_active: boolean;
    is_deleted: boolean;
  } | null;
  capitalized_line_cost?: string | null;
  unit_cost_base_snapshot?: string | null;
}

export interface GoodsReceipt {
  id: number;
  gr_number: string;
  outlet_id: number;
  purchase_order_id: number;
  purchase_order: {
    id: number;
    po_number: string;
    status: PurchaseOrderStatus;
    order_date: string;
  } | null;
  supplier_id: number;
  supplier: {
    id: number;
    code: string;
    name: string;
    contact_person: string | null;
    phone: string | null;
  } | null;
  status: GoodsReceiptStatus;
  received_date: string;
  delivery_note_number: string | null;
  notes: string | null;
  cancel_reason: string | null;
  created_by: string;
  created_by_user?: { id: string; name: string } | null;
  posted_by: string | null;
  posted_at: string | null;
  cancelled_by: string | null;
  cancelled_at: string | null;
  version: number;
  items?: GoodsReceiptItem[];
  events?: PurchaseOrderEvent[];
}

export interface GoodsReceiptItemPayload {
  purchase_order_item_id?: number;
  raw_material_id?: number;
  received_input_qty?: string;
  rejected_input_qty?: string;
  reject_reason?: string | null;
  reject_notes?: string | null;
}

export interface GoodsReceiptPayload {
  purchase_order_id?: number;
  received_date?: string;
  delivery_note_number?: string | null;
  notes?: string | null;
  version?: number;
  items: GoodsReceiptItemPayload[];
}

export type SupplierInvoiceStatus = 'unpaid' | 'partially_paid' | 'paid' | 'voided';

export interface SupplierInvoiceItem {
  id: number;
  supplier_invoice_id: number;
  purchase_order_item_id: number;
  raw_material_id: number;
  raw_material: {
    id: number;
    sku: string;
    name: string;
    base_unit_id: number | null;
    is_active: boolean;
    is_deleted: boolean;
  } | null;
  billed_input_qty: string;
  po_unit_price_gross_snapshot: string;
  billed_unit_price_gross: string;
  line_discount_total: string;
  line_net_before_tax: string;
  line_tax_amount: string;
  line_total_gross: string;
  line_capitalizable_cost_total: string;
  price_variance: string;
  notes: string | null;
}

export interface SupplierInvoice {
  id: number;
  invoice_number: string;
  normalized_invoice_number: string;
  outlet_id: number;
  supplier_id: number;
  supplier: { id: number; code: string; name: string; contact_person: string | null; phone: string | null } | null;
  purchase_order_id: number;
  purchase_order: { id: number; po_number: string; status: PurchaseOrderStatus; order_date: string } | null;
  status: SupplierInvoiceStatus;
  invoice_date: string;
  due_date: string;
  payment_terms_days_snapshot: number;
  tax_treatment: 'non_pkp_capitalize' | 'pkp_exclude_from_cost';
  tax_percent_snapshot: string;
  is_tax_inclusive: boolean;
  subtotal_gross: string;
  discount_total: string;
  dpp_total: string;
  tax_total: string;
  grand_total: string;
  price_variance_total: string;
  variance_reason: string | null;
  paid_amount: string;
  remaining_amount: string;
  notes: string | null;
  void_reason: string | null;
  created_by: string;
  created_by_user?: { id: string; name: string } | null;
  voided_by: string | null;
  voided_at: string | null;
  version: number;
  items?: SupplierInvoiceItem[];
  payments?: SupplierPayment[];
  events?: PurchaseOrderEvent[];
  created_at: string | null;
  updated_at: string | null;
}

export interface SupplierInvoiceItemPayload {
  purchase_order_item_id: number;
  billed_input_qty: string;
  unit_price_gross?: string | null;
  line_discount_total?: string | null;
  notes?: string | null;
}

export interface SupplierInvoicePayload {
  purchase_order_id: number;
  invoice_number: string;
  invoice_date?: string;
  due_date?: string | null;
  variance_reason?: string | null;
  notes?: string | null;
  items: SupplierInvoiceItemPayload[];
}

export type SupplierPaymentStatus = 'posted' | 'voided';

export interface SupplierPayment {
  id: number;
  outlet_id: number;
  supplier_id: number;
  supplier: { id: number; code: string; name: string } | null;
  supplier_invoice_id: number;
  invoice: {
    id: number;
    invoice_number: string;
    status: SupplierInvoiceStatus;
    grand_total: string;
    paid_amount: string;
    due_date: string;
  } | null;
  amount: string;
  payment_method: string;
  payment_date: string;
  reference_number: string | null;
  notes: string | null;
  status: SupplierPaymentStatus;
  idempotency_key?: string;
  void_reason: string | null;
  created_by: string;
  created_by_user?: { id: string; name: string } | null;
  voided_by: string | null;
  voided_at: string | null;
  version: number;
  created_at: string | null;
  updated_at: string | null;
}

export interface SupplierPaymentPayload {
  amount: string;
  payment_method: string;
  payment_date?: string | null;
  reference_number?: string | null;
  notes?: string | null;
}

export interface ApAgingBucket {
  invoice_count: number;
  remaining_amount: string;
}

export type ApAgingBucketKey =
  | 'not_due'
  | 'overdue_1_7'
  | 'overdue_8_30'
  | 'overdue_31_60'
  | 'overdue_61_plus';

export interface ApAgingRow {
  invoice_id: number;
  invoice_number: string;
  supplier_id: number;
  supplier_code: string;
  supplier_name: string;
  purchase_order_id: number;
  purchase_order_number: string;
  invoice_date: string;
  due_date: string;
  days_overdue: number;
  bucket: ApAgingBucketKey;
  status: SupplierInvoiceStatus;
  grand_total: string;
  paid_amount: string;
  remaining_amount: string;
}

export interface ApAgingResponse {
  as_of_date: string;
  timezone: string;
  buckets: Record<ApAgingBucketKey, ApAgingBucket>;
  totals: {
    invoice_count: number;
    grand_total: string;
    paid_amount: string;
    remaining_amount: string;
  };
  data: ApAgingRow[];
  meta: PaginationMeta;
}

export interface PurchasingListFilters {
  page?: number;
  per_page?: number;
  search?: string;
  status?: string;
  is_active?: boolean | '';
  supplier_id?: number | '';
  purchase_order_id?: number | '';
  supplier_invoice_id?: number | '';
  payment_method?: string;
  date_from?: string;
  date_to?: string;
  as_of_date?: string;
}
