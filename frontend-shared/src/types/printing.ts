/**
 * Thermal printing contracts shared by POS and Back Office (PRD-SR-PRT-001).
 */

export type PrinterConnectionType = 'network' | 'usb';
export type PrinterCharsPerLine = 32 | 42 | 48;

export type PrintDocumentType = 'receipt' | 'kot' | 'proforma' | 'void' | 'shift_report';
export type PrintPreviewDocumentType = PrintDocumentType | 'open_drawer' | 'test_print';
export type PrintJobStatus = 'pending' | 'printed' | 'failed';

export interface OutletPrinter {
  id: number;
  outlet_id: number;
  name: string;
  connection_type: PrinterConnectionType;
  host: string | null;
  port: number | null;
  usb_path: string | null;
  chars_per_line: PrinterCharsPerLine;
  supports_cash_drawer: boolean;
  is_active: boolean;
  version: number;
  updated_by: string | null;
  created_at: string | null;
  updated_at: string | null;
}

export interface OutletPrinterPayload {
  name: string;
  connection_type: PrinterConnectionType;
  host?: string | null;
  port?: number | null;
  usb_path?: string | null;
  chars_per_line: PrinterCharsPerLine;
  supports_cash_drawer?: boolean;
  is_active?: boolean;
  expected_version?: number;
}

export interface PrintStationRoute {
  id: number;
  outlet_id: number;
  station_key: string;
  name: string;
  document_type: PrintPreviewDocumentType | 'kot';
  product_category_id: number | null;
  printer_id: number;
  printer?: OutletPrinter | null;
  product_category?: { id: number; name: string } | null;
  is_active: boolean;
  version: number;
  updated_by: string | null;
  created_at: string | null;
  updated_at: string | null;
}

export interface PrintStationRoutePayload {
  station_key: string;
  name: string;
  document_type: PrintDocumentType;
  product_category_id?: number | null;
  printer_id: number;
  is_active?: boolean;
  expected_version?: number;
}

export interface PrintJobPrinterSnapshot {
  id: number;
  name: string;
  connection_type: PrinterConnectionType;
  host: string | null;
  port: number | null;
  usb_path: string | null;
  chars_per_line: number;
  supports_cash_drawer: boolean;
  is_active: boolean;
}

export interface PrintPreviewItem {
  name: string;
  qty: number;
  amount: string | null;
  modifiers: string[];
  notes: string[];
}

export interface PrintPreviewRow {
  label: string;
  value: string;
  emphasis?: boolean;
  divider?: boolean;
}

export interface PrintPreviewPayment {
  label: string;
  value: string;
  detail: string;
}

export interface PrintPreviewDocument {
  type: PrintPreviewDocumentType;
  chars_per_line: number;
  round_no?: number;
  title: string;
  subtitle: string[];
  header: string[];
  meta: Array<{ label: string; value: string }>;
  items: PrintPreviewItem[];
  rows: PrintPreviewRow[];
  payments: PrintPreviewPayment[];
  notes: string[];
  footer: string[];
  is_reprint: boolean;
  copy_number: number;
  reprint_reason: string | null;
  open_drawer: boolean;
}

export interface PrintJobEvent {
  id: number;
  print_job_id: number;
  event_type: string;
  actor_id: string | null;
  payload: Record<string, unknown> | null;
  created_at: string;
}

export interface PrintJob {
  id: number;
  batch_id: string;
  outlet_id: number;
  printer_id: number | null;
  printer_name: string | null;
  printer?: PrintJobPrinterSnapshot | null;
  station_key: string;
  station_name: string | null;
  document_type: PrintPreviewDocumentType;
  reference_type: string | null;
  reference_id: number | null;
  reference_number: string | null;
  source_job_id: number | null;
  is_reprint: boolean;
  copy_number: number;
  reprint_reason: string | null;
  requested_by: string | null;
  approved_by: string | null;
  status: PrintJobStatus;
  chars_per_line: number;
  preview: PrintPreviewDocument | null;
  content_base64?: string;
  content_sha256: string;
  byte_length: number;
  attempts: number;
  error_code: string | null;
  error_message: string | null;
  printed_at: string | null;
  events?: PrintJobEvent[];
  created_at: string | null;
  updated_at: string | null;
}

export interface PrintJobListMeta {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

export interface PrintingConfig {
  outlet_id: number;
  printers: OutletPrinter[];
  routes: PrintStationRoute[];
  require_pin_for_reprint: boolean;
  blind_close_enabled: boolean;
  max_bytes: number;
}

export interface CreatePrintJobPayload {
  document_type: PrintDocumentType;
  order_id?: number | null;
  open_bill_id?: number | null;
  open_bill_item_id?: number | null;
  shift_id?: number | null;
  round_no?: number | null;
}

export interface PrintJobActionPayload {
  reason: string;
  approval_username?: string | null;
  approval_pin?: string | null;
  source_job_id?: number | null;
}

export interface BridgeHealth {
  ok: boolean;
  service: string;
  version: string;
  max_body_bytes: number;
  mock_printers: boolean;
}
