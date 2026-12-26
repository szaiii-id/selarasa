import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import { createMemoryHistory, createRouter } from 'vue-router';
import MovementTable from '../MovementTable.vue';
import MovementDetailModal from '../MovementDetailModal.vue';
import { goodsReceiptIdOf } from '../../utils/movementDisplay';
import type { StockMovement } from '@/features/inventory/types/inventory';

const createRouterForTest = async () => {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', component: { template: '<div />' } },
      { path: '/purchasing/goods-receipts/:id', name: 'PurchasingGoodsReceiptDetail', component: { template: '<div />' } },
    ],
  });
  await router.push('/');
  await router.isReady();
  return router;
};

const goodsReceiptMovement = (overrides: Partial<StockMovement> = {}): StockMovement =>
  ({
    id: 100,
    raw_material_id: 7,
    user_id: 'user-1',
    movement_type: 'PURCHASE_IN',
    quantity: 10,
    balance_before: 0,
    balance_after: 10,
    reason: 'Goods receipt GR-OUTLET-01-20261222-0001 (PO-OUTLET-01-20261220-0001)',
    reference_id: 'goods_receipt:42',
    created_at: '2026-12-22T10:00:00Z',
    raw_material: { id: 7, sku: 'RM-1', name: 'Beras', unit: 'kg' },
    user: { id: 'user-1', name: 'Admin', role: 'admin' },
    ...overrides,
  } as StockMovement);

describe('goods receipt movement reversal block', () => {
  it('detects only PURCHASE_IN rows with goods_receipt reference', () => {
    expect(goodsReceiptIdOf(goodsReceiptMovement())).toBe(42);
    expect(goodsReceiptIdOf(goodsReceiptMovement({ reference_id: 'manual:1' }))).toBeNull();
    expect(goodsReceiptIdOf(goodsReceiptMovement({ movement_type: 'IN' }))).toBeNull();
    expect(goodsReceiptIdOf(goodsReceiptMovement({ reference_id: 'goods_receipt:abc' }))).toBeNull();
  });

  it('renders goods receipt link and hides reversal button in the movement table', async () => {
    const router = await createRouterForTest();
    const wrapper = mount(MovementTable, {
      props: {
        movements: [goodsReceiptMovement()],
        isLoading: false,
        errorMessage: null,
        canReverse: true,
      },
      global: { plugins: [router] },
    });

    expect(
      wrapper.findAll('button').some((button) => button.attributes('title') === 'Buat Koreksi / Reversal'),
    ).toBe(false);
    const link = wrapper.find('[data-testid="movement-goods-receipt-link"]');
    expect(link.exists()).toBe(true);
    expect(link.attributes('href')).toBe('/purchasing/goods-receipts/42');
  });

  it('hides reversal action in the detail modal and links to the goods receipt', async () => {
    const router = await createRouterForTest();
    const wrapper = mount(MovementDetailModal, {
      props: {
        isOpen: true,
        movement: goodsReceiptMovement(),
        canReverse: true,
      },
      global: {
        plugins: [router],
        stubs: { Teleport: true, Transition: false },
      },
    });

    expect(wrapper.text()).toContain('dikoreksi melalui alur Penerimaan Barang');
    expect(wrapper.text()).not.toContain('Buat Koreksi / Reversal');
    const link = wrapper.find('[data-testid="movement-detail-goods-receipt-link"]');
    expect(link.exists()).toBe(true);
    expect(link.attributes('href')).toBe('/purchasing/goods-receipts/42');
  });
});
