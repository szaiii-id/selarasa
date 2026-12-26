import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { purchasingApi } from '../../api/purchasingApi';
import { useSupplierStore } from '../supplierStore';
import { usePurchaseOrderStore } from '../purchaseOrderStore';
import { useGoodsReceiptStore } from '../goodsReceiptStore';
import { useSupplierInvoiceStore } from '../supplierInvoiceStore';
import { useSupplierPaymentStore } from '../supplierPaymentStore';
import { useApAgingStore } from '../apAgingStore';
import type {
  ApAgingResponse,
  GoodsReceipt,
  PurchaseOrder,
  Supplier,
  SupplierInvoice,
  SupplierPayment,
} from '../../types/purchasing';

vi.mock('../../api/purchasingApi', () => ({
  purchasingApi: {
    listSuppliers: vi.fn(),
    showSupplier: vi.fn(),
    createSupplier: vi.fn(),
    updateSupplier: vi.fn(),
    deactivateSupplier: vi.fn(),
    replaceSupplierItems: vi.fn(),
    listPurchaseOrders: vi.fn(),
    showPurchaseOrder: vi.fn(),
    createPurchaseOrder: vi.fn(),
    updatePurchaseOrder: vi.fn(),
    issuePurchaseOrder: vi.fn(),
    cancelPurchaseOrder: vi.fn(),
    shortClosePurchaseOrder: vi.fn(),
    exportPurchaseOrders: vi.fn(),
    listReceivablePos: vi.fn(),
    listGoodsReceipts: vi.fn(),
    showGoodsReceipt: vi.fn(),
    createGoodsReceipt: vi.fn(),
    updateGoodsReceipt: vi.fn(),
    postGoodsReceipt: vi.fn(),
    cancelGoodsReceipt: vi.fn(),
    listInvoices: vi.fn(),
    showInvoice: vi.fn(),
    createInvoice: vi.fn(),
    voidInvoice: vi.fn(),
    exportInvoices: vi.fn(),
    listPayments: vi.fn(),
    showPayment: vi.fn(),
    createPayment: vi.fn(),
    voidPayment: vi.fn(),
    getApAging: vi.fn(),
    exportApAging: vi.fn(),
  },
}));

const meta = { current_page: 1, last_page: 1, per_page: 15, total: 1 };

const supplier = {
  id: 5,
  code: 'SUP-1',
  name: 'Supplier Satu',
  contact_person: null,
  phone: null,
  email: null,
  is_active: true,
  version: 1,
  created_at: null,
  updated_at: null,
} as Supplier;

const po = {
  id: 11,
  po_number: 'PO-OUTLET-01-20261220-0001',
  outlet_id: 1,
  supplier_id: 5,
  supplier: null,
  status: 'draft',
  order_date: '2026-12-20',
  expected_delivery_date: null,
  notes: null,
  cancel_reason: null,
  close_reason: null,
  created_by: 'user-1',
  issued_by: null,
  issued_at: null,
  closed_by: null,
  closed_at: null,
  cancelled_by: null,
  cancelled_at: null,
  version: 1,
} as PurchaseOrder;

const gr = {
  id: 21,
  gr_number: 'GR-OUTLET-01-20261222-0001',
  outlet_id: 1,
  purchase_order_id: 11,
  purchase_order: null,
  supplier_id: 5,
  supplier: null,
  status: 'draft',
  received_date: '2026-12-22',
  delivery_note_number: null,
  notes: null,
  cancel_reason: null,
  created_by: 'user-1',
  posted_by: null,
  posted_at: null,
  cancelled_by: null,
  cancelled_at: null,
  version: 1,
  items: [],
  events: [],
} as GoodsReceipt;

const invoice = {
  id: 31,
  invoice_number: 'INV-1',
  normalized_invoice_number: 'INV-1',
  outlet_id: 1,
  supplier_id: 5,
  supplier: null,
  purchase_order_id: 11,
  purchase_order: null,
  status: 'unpaid',
  invoice_date: '2026-12-20',
  due_date: '2027-01-19',
  payment_terms_days_snapshot: 30,
  tax_treatment: 'non_pkp_capitalize',
  tax_percent_snapshot: '0.00',
  is_tax_inclusive: false,
  subtotal_gross: '100000.00',
  discount_total: '0.00',
  dpp_total: '100000.00',
  tax_total: '0.00',
  grand_total: '100000.00',
  price_variance_total: '0.00',
  variance_reason: null,
  paid_amount: '0.00',
  remaining_amount: '100000.00',
  notes: null,
  void_reason: null,
  created_by: 'user-1',
  voided_by: null,
  voided_at: null,
  version: 1,
  created_at: null,
  updated_at: null,
} as SupplierInvoice;

const payment = {
  id: 41,
  outlet_id: 1,
  supplier_id: 5,
  supplier: null,
  supplier_invoice_id: 31,
  invoice: null,
  amount: '40000.00',
  payment_method: 'bank_transfer',
  payment_date: '2026-12-25',
  reference_number: null,
  notes: null,
  status: 'posted',
  void_reason: null,
  created_by: 'user-1',
  voided_by: null,
  voided_at: null,
  version: 1,
  created_at: null,
  updated_at: null,
} as SupplierPayment;

const aging = {
  as_of_date: '2027-01-15',
  timezone: 'Asia/Jakarta',
  buckets: {
    not_due: { invoice_count: 1, remaining_amount: '60000.00' },
    overdue_1_7: { invoice_count: 0, remaining_amount: '0.00' },
    overdue_8_30: { invoice_count: 0, remaining_amount: '0.00' },
    overdue_31_60: { invoice_count: 0, remaining_amount: '0.00' },
    overdue_61_plus: { invoice_count: 0, remaining_amount: '0.00' },
  },
  totals: { invoice_count: 1, grand_total: '100000.00', paid_amount: '40000.00', remaining_amount: '60000.00' },
  data: [],
  meta,
} as ApAgingResponse;

beforeEach(() => {
  setActivePinia(createPinia());
  vi.clearAllMocks();
  Object.defineProperty(URL, 'createObjectURL', { writable: true, configurable: true, value: vi.fn(() => 'blob:mock') });
  Object.defineProperty(URL, 'revokeObjectURL', { writable: true, configurable: true, value: vi.fn() });
  vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => undefined);
});

describe('purchasing stores', () => {
  it('loads suppliers and maps duplicate invoice conflict code', async () => {
    vi.mocked(purchasingApi.listSuppliers).mockResolvedValue({
      data: { data: [supplier], meta },
    } as never);

    const store = useSupplierStore();
    expect(await store.fetchList({ search: 'sup' })).toBe(true);
    expect(store.suppliers).toHaveLength(1);
    expect(store.meta.total).toBe(1);

    vi.mocked(purchasingApi.createSupplier).mockRejectedValue({
      response: { status: 409, data: { code: 'duplicate_invoice_number', message: 'dup' } },
    });
    expect(await store.create({ code: 'SUP-2', name: 'Dua' })).toBeNull();
    expect(store.errorCode).toBe('duplicate_invoice_number');
    expect(store.errorMessage).toContain('Nomor invoice supplier sudah tercatat');
  });

  it('creates, issues, cancels purchase orders and posts goods receipts with idempotency keys', async () => {
    vi.mocked(purchasingApi.createPurchaseOrder).mockResolvedValue({ data: { data: po } } as never);
    vi.mocked(purchasingApi.issuePurchaseOrder).mockResolvedValue({
      data: { data: { ...po, status: 'issued', version: 2 } },
    } as never);
    vi.mocked(purchasingApi.shortClosePurchaseOrder).mockResolvedValue({
      data: { data: { ...po, status: 'short_closed', version: 3 } },
    } as never);
    vi.mocked(purchasingApi.listGoodsReceipts).mockResolvedValue({ data: { data: [gr], meta } } as never);
    vi.mocked(purchasingApi.postGoodsReceipt).mockResolvedValue({
      data: { data: { ...gr, status: 'posted', version: 2 } },
    } as never);

    const poStore = usePurchaseOrderStore();
    expect(await poStore.create({ supplier_id: 5, items: [] })).toMatchObject({ id: 11 });
    expect((await poStore.issue(11, 1))?.status).toBe('issued');
    expect((await poStore.shortClose(11, 2, 'tidak jadi'))?.status).toBe('short_closed');

    const grStore = useGoodsReceiptStore();
    expect(await grStore.fetchList({ status: 'draft' })).toBe(true);
    expect(grStore.receipts).toHaveLength(1);
    const posted = await grStore.post(21, 1, 'key-post-1');
    expect(posted?.status).toBe('posted');
    expect(purchasingApi.postGoodsReceipt).toHaveBeenCalledWith(21, 1, 'key-post-1');
  });

  it('handles invoice 3-way match conflicts and payment idempotency/void state', async () => {
    vi.mocked(purchasingApi.createInvoice).mockRejectedValue({
      response: {
        status: 409,
        data: {
          code: 'invoice_exceeds_goods_receipt',
          message: 'exceeds',
          errors: { items: ['melebihi'] },
        },
      },
    });
    vi.mocked(purchasingApi.listInvoices).mockResolvedValue({ data: { data: [invoice], meta } } as never);
    vi.mocked(purchasingApi.createPayment).mockResolvedValue({
      data: { data: payment, invoice: { ...invoice, status: 'partially_paid', paid_amount: '40000.00', version: 2 } },
    } as never);
    vi.mocked(purchasingApi.voidPayment).mockResolvedValue({
      data: { data: { ...payment, status: 'voided', version: 2 }, invoice },
    } as never);
    vi.mocked(purchasingApi.getApAging).mockResolvedValue({ data: aging } as never);

    const invoiceStore = useSupplierInvoiceStore();
    expect(await invoiceStore.fetchList({ status: 'unpaid' })).toBe(true);
    expect(invoiceStore.invoices).toHaveLength(1);
    expect(await invoiceStore.create({ purchase_order_id: 11, invoice_number: 'INV-1', items: [] })).toBeNull();
    expect(invoiceStore.errorCode).toBe('invoice_exceeds_goods_receipt');
    expect(invoiceStore.validationErrors.items).toEqual(['melebihi']);

    const paymentStore = useSupplierPaymentStore();
    const paid = await paymentStore.create(
      31,
      { amount: '40000', payment_method: 'bank_transfer' },
      'pay-key-1',
    );
    expect(paid?.amount).toBe('40000.00');
    expect(paymentStore.lastInvoice?.status).toBe('partially_paid');
    expect(purchasingApi.createPayment).toHaveBeenCalledWith(
      31,
      expect.objectContaining({ amount: '40000', payment_method: 'bank_transfer' }),
      'pay-key-1',
    );

    const voided = await paymentStore.voidPayment(41, 1, 'salah transfer');
    expect(voided?.status).toBe('voided');
    expect(paymentStore.lastInvoice?.status).toBe('unpaid');

    const agingStore = useApAgingStore();
    expect(await agingStore.fetchReport({ as_of_date: '2027-01-15' })).toBe(true);
    expect(agingStore.report?.buckets.not_due.remaining_amount).toBe('60000.00');
  });

  it('exports CSV blobs and exposes CSV errors', async () => {
    vi.mocked(purchasingApi.exportInvoices).mockResolvedValue({
      data: new Blob(['a,b\n'], { type: 'text/csv' }),
      headers: { 'content-disposition': 'attachment; filename="supplier-invoices.csv"' },
    } as never);

    const invoiceStore = useSupplierInvoiceStore();
    expect(await invoiceStore.exportCsv()).toBe(true);

    vi.mocked(purchasingApi.exportApAging).mockRejectedValue({
      response: {
        status: 422,
        data: new Blob([JSON.stringify({ code: 'export_limit_exceeded' })], { type: 'application/json' }),
      },
    });
    const agingStore = useApAgingStore();
    expect(await agingStore.exportCsv()).toBe(false);
    expect(agingStore.errorMessage).toContain('10.000 baris');
  });
});
