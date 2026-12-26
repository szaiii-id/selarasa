import api from '@/shared/api/axios';
import type {
  ApAgingResponse,
  GoodsReceipt,
  GoodsReceiptPayload,
  PaginatedList,
  PurchaseOrder,
  PurchaseOrderPayload,
  PurchasingListFilters,
  Supplier,
  SupplierInvoice,
  SupplierInvoicePayload,
  SupplierItemPayload,
  SupplierPayload,
  SupplierPayment,
  SupplierPaymentPayload,
} from '../types/purchasing';

const BASE = '/backoffice/purchasing';

interface SingleResponse<T> {
  message?: string;
  data: T;
}

export const purchasingApi = {
  // ==========================================
  // SUPPLIERS
  // ==========================================
  listSuppliers(params: PurchasingListFilters = {}) {
    return api.get<PaginatedList<Supplier>>(`${BASE}/suppliers`, { params });
  },

  showSupplier(id: number) {
    return api.get<SingleResponse<Supplier>>(`${BASE}/suppliers/${id}`);
  },

  createSupplier(payload: SupplierPayload) {
    return api.post<SingleResponse<Supplier>>(`${BASE}/suppliers`, payload);
  },

  updateSupplier(id: number, payload: SupplierPayload) {
    return api.put<SingleResponse<Supplier>>(`${BASE}/suppliers/${id}`, payload);
  },

  deactivateSupplier(id: number, version?: number) {
    return api.delete<SingleResponse<Supplier>>(`${BASE}/suppliers/${id}`, {
      data: version !== undefined ? { version } : {},
    });
  },

  replaceSupplierItems(id: number, items: SupplierItemPayload[]) {
    return api.put<SingleResponse<Supplier>>(`${BASE}/suppliers/${id}/items`, { items });
  },

  // ==========================================
  // PURCHASE ORDERS
  // ==========================================
  listPurchaseOrders(params: PurchasingListFilters = {}) {
    return api.get<PaginatedList<PurchaseOrder>>(`${BASE}/purchase-orders`, { params });
  },

  showPurchaseOrder(id: number) {
    return api.get<SingleResponse<PurchaseOrder>>(`${BASE}/purchase-orders/${id}`);
  },

  createPurchaseOrder(payload: PurchaseOrderPayload) {
    return api.post<SingleResponse<PurchaseOrder>>(`${BASE}/purchase-orders`, payload);
  },

  updatePurchaseOrder(id: number, payload: PurchaseOrderPayload) {
    return api.put<SingleResponse<PurchaseOrder>>(`${BASE}/purchase-orders/${id}`, payload);
  },

  issuePurchaseOrder(id: number, version: number) {
    return api.post<SingleResponse<PurchaseOrder>>(`${BASE}/purchase-orders/${id}/issue`, { version });
  },

  cancelPurchaseOrder(id: number, version: number, reason: string) {
    return api.post<SingleResponse<PurchaseOrder>>(`${BASE}/purchase-orders/${id}/cancel`, {
      version,
      reason,
    });
  },

  shortClosePurchaseOrder(id: number, version: number, reason: string) {
    return api.post<SingleResponse<PurchaseOrder>>(`${BASE}/purchase-orders/${id}/short-close`, {
      version,
      reason,
    });
  },

  exportPurchaseOrders(params: PurchasingListFilters = {}) {
    return api.get<Blob>(`${BASE}/purchase-orders/export`, {
      params,
      responseType: 'blob',
    });
  },

  // ==========================================
  // GOODS RECEIPTS
  // ==========================================
  listReceivablePos() {
    return api.get<{ data: PurchaseOrder[] }>(`${BASE}/receivable-pos`);
  },

  listGoodsReceipts(params: PurchasingListFilters = {}) {
    return api.get<PaginatedList<GoodsReceipt>>(`${BASE}/goods-receipts`, { params });
  },

  showGoodsReceipt(id: number) {
    return api.get<SingleResponse<GoodsReceipt>>(`${BASE}/goods-receipts/${id}`);
  },

  createGoodsReceipt(payload: GoodsReceiptPayload) {
    return api.post<SingleResponse<GoodsReceipt>>(`${BASE}/goods-receipts`, payload);
  },

  updateGoodsReceipt(id: number, payload: GoodsReceiptPayload) {
    return api.put<SingleResponse<GoodsReceipt>>(`${BASE}/goods-receipts/${id}`, payload);
  },

  postGoodsReceipt(id: number, version: number, idempotencyKey: string) {
    return api.post<SingleResponse<GoodsReceipt>>(
      `${BASE}/goods-receipts/${id}/post`,
      { version },
      { headers: { 'Idempotency-Key': idempotencyKey } },
    );
  },

  cancelGoodsReceipt(id: number, version: number, reason: string) {
    return api.post<SingleResponse<GoodsReceipt>>(`${BASE}/goods-receipts/${id}/cancel`, {
      version,
      reason,
    });
  },

  // ==========================================
  // SUPPLIER INVOICES
  // ==========================================
  listInvoices(params: PurchasingListFilters = {}) {
    return api.get<PaginatedList<SupplierInvoice>>(`${BASE}/invoices`, { params });
  },

  showInvoice(id: number) {
    return api.get<SingleResponse<SupplierInvoice>>(`${BASE}/invoices/${id}`);
  },

  createInvoice(payload: SupplierInvoicePayload) {
    return api.post<SingleResponse<SupplierInvoice>>(`${BASE}/invoices`, payload);
  },

  voidInvoice(id: number, version: number, reason: string) {
    return api.post<SingleResponse<SupplierInvoice>>(`${BASE}/invoices/${id}/void`, {
      version,
      reason,
    });
  },

  exportInvoices(params: PurchasingListFilters = {}) {
    return api.get<Blob>(`${BASE}/invoices/export`, {
      params,
      responseType: 'blob',
    });
  },

  // ==========================================
  // SUPPLIER PAYMENTS
  // ==========================================
  listPayments(params: PurchasingListFilters = {}) {
    return api.get<PaginatedList<SupplierPayment>>(`${BASE}/payments`, { params });
  },

  showPayment(id: number) {
    return api.get<SingleResponse<SupplierPayment>>(`${BASE}/payments/${id}`);
  },

  createPayment(invoiceId: number, payload: SupplierPaymentPayload, idempotencyKey: string) {
    return api.post<SingleResponse<SupplierPayment> & { invoice: SupplierInvoice }>(
      `${BASE}/invoices/${invoiceId}/payments`,
      payload,
      { headers: { 'Idempotency-Key': idempotencyKey } },
    );
  },

  voidPayment(id: number, version: number, reason: string) {
    return api.post<SingleResponse<SupplierPayment> & { invoice: SupplierInvoice }>(
      `${BASE}/payments/${id}/void`,
      { version, reason },
    );
  },

  // ==========================================
  // AP AGING
  // ==========================================
  getApAging(params: PurchasingListFilters = {}) {
    return api.get<ApAgingResponse>(`${BASE}/ap-aging`, { params });
  },

  exportApAging(params: PurchasingListFilters = {}) {
    return api.get<Blob>(`${BASE}/ap-aging/export`, {
      params,
      responseType: 'blob',
    });
  },

  // ==========================================
  // LOOKUPS (reuse existing masters)
  // ==========================================
  getMaterials(params: Record<string, unknown> = {}) {
    return api.get<{ data: Array<{
      id: number;
      sku: string;
      name: string;
      base_unit_id: number | null;
      base_unit?: { id: number; code: string; name: string } | null;
      is_active: boolean;
      is_deleted?: boolean;
    }> }>('/backoffice/inventory/materials', { params });
  },

  getUnits(params: Record<string, unknown> = {}) {
    return api.get<{ data: Array<{ id: number; code: string; name: string; is_active: boolean }> }>(
      '/backoffice/inventory/units',
      { params },
    );
  },

};

