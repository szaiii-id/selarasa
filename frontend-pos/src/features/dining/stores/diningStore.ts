import { defineStore } from 'pinia';
import { computed, ref } from 'vue';
import { diningApi } from '@/features/dining/api/diningApi';
import { withDiningErrorMessage } from '@/features/dining/utils/diningError';
import { newIdempotencyKey } from '@shared/utils/idempotencyKey';
import { toOrderError } from '@shared/utils/orderError';
import type {
  DiningAreaWithTables,
  OpenBill,
  OpenBillKotTicket,
  OpenBillQuote,
} from '@shared/types/dining';
import type { CheckoutPaymentLine, OrderError, OrderQuote, PosOrder } from '@shared/types/order';

/**
 * POS Open Bill state. Also exposes the drawer-compatible members
 * (`quote`, `isQuoting`, `isSubmitting`, `error`, `loadQuote`, `settle`,
 * `resetCheckout`) so CheckoutDrawer can run in `settle-open-bill` mode.
 */
export const useDiningStore = defineStore('dining', () => {
  const areas = ref<DiningAreaWithTables[]>([]);
  const bills = ref<OpenBill[]>([]);
  const activeBill = ref<OpenBill | null>(null);

  const quote = ref<OpenBillQuote | null>(null);
  const isQuoting = ref(false);
  const isSubmitting = ref(false);
  const error = ref<OrderError | null>(null);

  const lastKot = ref<OpenBillKotTicket | null>(null);
  const lastSettledOrder = ref<PosOrder | null>(null);

  /**
   * The checkout drawer speaks OrderQuote; map the bill quote into it.
   */
  const drawerQuote = computed<OrderQuote | null>(() => {
    const current = quote.value;
    if (current === null) return null;

    return {
      channel: { id: current.bill_id, code: 'open_bill', name: `Bill ${current.bill_number}`, type: 'direct' },
      channel_config_hash: '',
      tax_inclusive: false,
      subtotal_amount: current.subtotal_amount,
      service_charge_amount: current.service_charge_amount,
      item_tax_amount: current.item_tax_amount,
      service_charge_tax_amount: current.service_charge_tax_amount,
      tax_amount: current.tax_amount,
      rounding_amount: current.rounding_amount,
      grand_total: current.grand_total,
      items: current.items.map((item) => ({
        variant_id: item.item_id,
        product_name: item.product_name,
        variant_name: item.variant_name,
        quantity: item.quantity,
        unit_base_price: item.unit_price,
        unit_modifiers_total: '0.00',
        unit_price: item.unit_price,
        line_subtotal: item.line_subtotal,
        modifiers: item.modifiers.map((modifier) => ({
          modifier_option_id: 0,
          group_name: '',
          option_name: modifier.option_name,
          price_delta: modifier.price_delta,
        })),
      })),
      payment_policy: current.payment_policy,
      full_cash_rounding_preview: {
        rounding_amount: '0.00',
        cash_payable: current.grand_total,
      },
    };
  });

  const clearError = (): void => {
    error.value = null;
  };

  const handleError = (caught: unknown, fallback: string): void => {
    const mapped = withDiningErrorMessage(toOrderError(caught));
    error.value = mapped.message === 'Permintaan order gagal.' ? { ...mapped, message: fallback } : mapped;
  };

  const loadAreas = async (): Promise<boolean> => {
    clearError();

    try {
      areas.value = (await diningApi.areas()).data.data;
      return true;
    } catch (caught) {
      handleError(caught, 'Gagal memuat area & meja.');
      return false;
    }
  };

  const loadBills = async (): Promise<boolean> => {
    clearError();

    try {
      bills.value = (await diningApi.bills()).data.data;
      return true;
    } catch (caught) {
      handleError(caught, 'Gagal memuat tagihan terbuka.');
      return false;
    }
  };

  const loadBill = async (id: number): Promise<boolean> => {
    clearError();

    try {
      activeBill.value = (await diningApi.show(id)).data.data;
      return true;
    } catch (caught) {
      handleError(caught, 'Gagal memuat tagihan.');
      return false;
    }
  };

  const openBill = async (payload: { channel_id: number; dining_table_id?: number | null; guest_label?: string | null }): Promise<boolean> => {
    isSubmitting.value = true;
    clearError();

    try {
      activeBill.value = (await diningApi.open(payload)).data.data;
      await loadAreas();
      return true;
    } catch (caught) {
      handleError(caught, 'Gagal membuka tagihan.');
      return false;
    } finally {
      isSubmitting.value = false;
    }
  };

  const addItem = async (variantId: number, optionIds: number[] = [], quantity = 1, notes: string | null = null): Promise<boolean> => {
    const bill = activeBill.value;
    if (bill === null) return false;
    isSubmitting.value = true;
    clearError();

    try {
      await diningApi.addItem(bill.id, {
        expected_version: bill.version,
        variant_id: variantId,
        quantity,
        selected_option_ids: optionIds,
        notes,
      });
      await loadBill(bill.id);
      return true;
    } catch (caught) {
      handleError(caught, 'Gagal menambah item.');
      return false;
    } finally {
      isSubmitting.value = false;
    }
  };

  const updateItemQuantity = async (itemId: number, quantity: number): Promise<boolean> => {
    const bill = activeBill.value;
    if (bill === null || quantity < 1) return false;
    clearError();

    try {
      await diningApi.updateItem(bill.id, itemId, { expected_version: bill.version, quantity });
      await loadBill(bill.id);
      return true;
    } catch (caught) {
      handleError(caught, 'Gagal mengubah item.');
      return false;
    }
  };

  const removeItem = async (itemId: number): Promise<boolean> => {
    const bill = activeBill.value;
    if (bill === null) return false;
    clearError();

    try {
      await diningApi.removeItem(bill.id, itemId, bill.version);
      await loadBill(bill.id);
      return true;
    } catch (caught) {
      handleError(caught, 'Gagal menghapus item.');
      return false;
    }
  };

  const fire = async (): Promise<boolean> => {
    const bill = activeBill.value;
    if (bill === null) return false;
    isSubmitting.value = true;
    clearError();

    try {
      const response = await diningApi.fire(bill.id, bill.version, newIdempotencyKey());
      lastKot.value = (response.data.data.kot_ticket as OpenBillKotTicket) ?? null;
      await loadBill(bill.id);
      return true;
    } catch (caught) {
      handleError(caught, 'Gagal mengirim ronde ke dapur.');
      return false;
    } finally {
      isSubmitting.value = false;
    }
  };

  const voidItem = async (itemId: number, reason: string, approval?: { username: string; pin: string }): Promise<boolean> => {
    const bill = activeBill.value;
    if (bill === null) return false;
    isSubmitting.value = true;
    clearError();

    try {
      await diningApi.voidItem(
        bill.id,
        itemId,
        {
          expected_version: bill.version,
          reason,
          approval_username: approval?.username ?? null,
          approval_pin: approval?.pin ?? null,
        },
        newIdempotencyKey(),
      );
      await loadBill(bill.id);
      return true;
    } catch (caught) {
      handleError(caught, 'Gagal membatalkan item.');
      return false;
    } finally {
      isSubmitting.value = false;
    }
  };

  const moveTable = async (targetTableId: number | null): Promise<boolean> => {
    const bill = activeBill.value;
    if (bill === null) return false;
    clearError();

    try {
      activeBill.value = (await diningApi.moveTable(
        bill.id,
        { expected_version: bill.version, target_dining_table_id: targetTableId },
        newIdempotencyKey(),
      )).data.data;
      await loadAreas();
      return true;
    } catch (caught) {
      handleError(caught, 'Gagal memindahkan meja.');
      return false;
    }
  };

  const mergeInto = async (sourceBillId: number, approval?: { username: string; pin: string }): Promise<boolean> => {
    const bill = activeBill.value;
    if (bill === null) return false;
    clearError();

    try {
      const source = bills.value.find((row) => row.id === sourceBillId);
      let sourceVersion = source?.version;

      if (sourceVersion === undefined) {
        sourceVersion = (await diningApi.show(sourceBillId)).data.data.version;
      }

      activeBill.value = (await diningApi.merge(
        bill.id,
        {
          expected_version: bill.version,
          source_bill_id: sourceBillId,
          source_expected_version: sourceVersion,
          approval_username: approval?.username ?? null,
          approval_pin: approval?.pin ?? null,
        },
        newIdempotencyKey(),
      )).data.data;
      await loadAreas();
      await loadBills();
      return true;
    } catch (caught) {
      handleError(caught, 'Gagal menggabungkan tagihan.');
      return false;
    }
  };

  const splitBill = async (
    items: Array<number | { open_bill_item_id: number; qty: number }>,
    reason: string,
    approval?: { username: string; pin: string },
  ): Promise<boolean> => {
    const bill = activeBill.value;
    if (bill === null) return false;
    isSubmitting.value = true;
    clearError();

    try {
      const trimmedReason = reason.trim();
      const usesPartialSpecs = items.some((item) => typeof item !== 'number');
      const result = (await diningApi.split(
        bill.id,
        {
          expected_version: bill.version,
          ...(usesPartialSpecs
            ? {
                items: items.map((item) =>
                  typeof item === 'number'
                    ? { open_bill_item_id: item }
                    : { open_bill_item_id: item.open_bill_item_id, qty: item.qty },
                ),
              }
            : { item_ids: items as number[] }),
          reason: trimmedReason === '' ? null : trimmedReason,
          approval_username: approval?.username ?? null,
          approval_pin: approval?.pin ?? null,
        },
        newIdempotencyKey(),
      )).data.data;
      activeBill.value = result.source_bill;
      await loadAreas();
      await loadBills();
      return true;
    } catch (caught) {
      handleError(caught, 'Gagal memisahkan tagihan.');
      return false;
    } finally {
      isSubmitting.value = false;
    }
  };

  const equalSplit = async (
    parts: number,
    reason: string,
    approval?: { username: string; pin: string },
  ): Promise<boolean> => {
    const bill = activeBill.value;
    if (bill === null) return false;
    isSubmitting.value = true;
    clearError();

    try {
      const trimmedReason = reason.trim();
      const result = (await diningApi.equalSplit(
        bill.id,
        {
          expected_version: bill.version,
          parts,
          reason: trimmedReason === '' ? null : trimmedReason,
          approval_username: approval?.username ?? null,
          approval_pin: approval?.pin ?? null,
        },
        newIdempotencyKey(),
      )).data.data;
      activeBill.value = result.share_bills[0] ?? result.source_bill;
      await loadAreas();
      await loadBills();
      return true;
    } catch (caught) {
      handleError(caught, 'Gagal membagi rata tagihan.');
      return false;
    } finally {
      isSubmitting.value = false;
    }
  };

  const moveGroup = async (targetTableId: number | null): Promise<boolean> => {
    const bill = activeBill.value;
    if (bill === null) return false;
    isSubmitting.value = true;
    clearError();

    try {
      activeBill.value = (await diningApi.moveGroup(
        bill.id,
        {
          expected_group_version: bill.split_group_version ?? 0,
          expected_bill_version: bill.version,
          target_dining_table_id: targetTableId,
        },
        newIdempotencyKey(),
      )).data.data;
      await loadAreas();
      await loadBills();
      return true;
    } catch (caught) {
      handleError(caught, 'Gagal memindahkan grup tagihan.');
      return false;
    } finally {
      isSubmitting.value = false;
    }
  };

  const printProforma = async (approval?: { username: string; pin: string }): Promise<boolean> => {
    const bill = activeBill.value;
    if (bill === null) return false;
    clearError();

    try {
      activeBill.value = (await diningApi.printProforma(bill.id, {
        approval_username: approval?.username ?? null,
        approval_pin: approval?.pin ?? null,
      })).data.data;
      return true;
    } catch (caught) {
      handleError(caught, 'Gagal mencetak bill sementara.');
      return false;
    }
  };

  const cancelBill = async (reason: string, approval?: { username: string; pin: string }): Promise<boolean> => {
    const bill = activeBill.value;
    if (bill === null) return false;
    isSubmitting.value = true;
    clearError();

    try {
      activeBill.value = (await diningApi.cancel(
        bill.id,
        {
          expected_version: bill.version,
          reason,
          approval_username: approval?.username ?? null,
          approval_pin: approval?.pin ?? null,
        },
        newIdempotencyKey(),
      )).data.data;
      await loadAreas();
      return true;
    } catch (caught) {
      handleError(caught, 'Gagal membatalkan tagihan.');
      return false;
    } finally {
      isSubmitting.value = false;
    }
  };

  // ==========================================
  // SETTLE (CheckoutDrawer adapter)
  // ==========================================

  const loadQuote = async (billId: number): Promise<boolean> => {
    isQuoting.value = true;
    clearError();
    quote.value = null;

    try {
      quote.value = (await diningApi.quote(billId)).data.data;
      return true;
    } catch (caught) {
      handleError(caught, 'Gagal menghitung tagihan.');
      return false;
    } finally {
      isQuoting.value = false;
    }
  };

  const settle = async (
    billId: number,
    payments: CheckoutPaymentLine[],
    expectedGrandTotal: string,
    expectedRoundingMode: string | null,
    idempotencyKey: string,
  ): Promise<PosOrder | null> => {
    const bill = activeBill.value;
    isSubmitting.value = true;
    clearError();

    try {
      const response = await diningApi.settle(
        billId,
        {
          expected_version: bill?.version ?? 0,
          expected_grand_total: expectedGrandTotal,
          expected_rounding_mode: expectedRoundingMode,
          payments,
        },
        idempotencyKey,
      );

      lastSettledOrder.value = response.data.data as PosOrder;
      activeBill.value = null;
      await loadAreas();
      return lastSettledOrder.value;
    } catch (caught) {
      handleError(caught, 'Gagal menyelesaikan pembayaran.');
      return null;
    } finally {
      isSubmitting.value = false;
    }
  };

  const resetCheckout = (): void => {
    quote.value = null;
    error.value = null;
  };

  return {
    areas,
    bills,
    activeBill,
    quote,
    drawerQuote,
    isQuoting,
    isSubmitting,
    error,
    lastKot,
    lastSettledOrder,
    loadAreas,
    loadBills,
    loadBill,
    openBill,
    addItem,
    updateItemQuantity,
    removeItem,
    fire,
    voidItem,
    moveTable,
    mergeInto,
    moveGroup,
    printProforma,
    splitBill,
    equalSplit,
    cancelBill,
    loadQuote,
    settle,
    resetCheckout,
  };
});
