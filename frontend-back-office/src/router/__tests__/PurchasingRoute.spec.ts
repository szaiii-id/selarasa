// @vitest-environment jsdom
import { describe, expect, it } from 'vitest';
import router from '@/router';

describe('Purchasing routes', () => {
  const find = (name: string) => router.getRoutes().find((route) => route.name === name);

  it('registers supplier and goods receipt routes for inventory-capable roles', () => {
    for (const name of ['PurchasingSuppliers', 'PurchasingGoodsReceipts', 'PurchasingGoodsReceiptDetail']) {
      expect(find(name)?.meta.allowedRoles).toEqual(['admin', 'manager', 'inventory']);
    }
  });

  it('restricts purchase orders, invoices, payments and AP aging to admin and manager', () => {
    for (const name of [
      'PurchasingPurchaseOrders',
      'PurchasingInvoices',
      'PurchasingInvoiceDetail',
      'PurchasingPayments',
      'PurchasingApAging',
    ]) {
      expect(find(name)?.meta.allowedRoles).toEqual(['admin', 'manager']);
    }
  });

  it('registers expected paths', () => {
    expect(find('PurchasingSuppliers')?.path).toBe('/purchasing/suppliers');
    expect(find('PurchasingGoodsReceiptDetail')?.path).toBe('/purchasing/goods-receipts/:id');
    expect(find('PurchasingInvoices')?.path).toBe('/purchasing/invoices');
    expect(find('PurchasingApAging')?.path).toBe('/purchasing/ap-aging');
  });
});
