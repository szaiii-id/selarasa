<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useOrderStore } from '@/features/order/stores/orderStore';
import { useDiningStore } from '@/features/dining/stores/diningStore';
import { useOfflineStore } from '@/features/offline/stores/offlineStore';
import type { OfflineOutboxOrder } from '@/features/offline/types';
import QrisPaymentPanel from '@/features/payment/components/QrisPaymentPanel.vue';
import { newIdempotencyKey } from '@shared/utils/idempotencyKey';
import AlertBanner from '@/shared/components/common/AlertBanner.vue';
import { formatRupiah, fromMinorUnits, toMinorUnits } from '@shared/utils/money';
import { calculateCashRounding, type CashRoundingMode } from '@shared/utils/paymentRounding';
import { useModalFocus } from '@shared/composables/useModalFocus';
import type { CartLine } from '@/features/cashier/stores/cartStore';
import type { CheckoutPaymentLine, PaymentMethod, PosOrder } from '@shared/types/order';

const props = defineProps<{
  isOpen: boolean;
  channelId: number | null;
  lines: CartLine[];
  /** `settle-open-bill` reuses this drawer for Open Bill payment. */
  mode?: 'checkout' | 'settle-open-bill';
  openBillId?: number | null;
  billVersion?: number | null;
  resumeIntentUuid?: string | null;
}>();

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'paid', order: PosOrder): void;
  (e: 'partial-opened', order: PosOrder): void;
  (e: 'open-drawer'): void;
  (e: 'offline-paid', order: OfflineOutboxOrder): void;
  (e: 'catalog-changed'): void;
  (e: 'shift-ended', code: 'no_open_shift' | 'shift_not_open'): void;
  (e: 'grace-exhausted'): void;
}>();

interface PaymentDraft {
  method: PaymentMethod;
  amount: string;
  cashReceived: string;
  reference: string;
  issuer: string;
  last4: string;
}

const orderStore = useOrderStore();
const diningStore = useDiningStore();
const offlineStore = useOfflineStore();

const isSettle = computed(() => props.mode === 'settle-open-bill');
const isOfflineMode = computed(
  () => !isSettle.value && (offlineStore.isOffline || orderStore.isOfflineQuote),
);
const isQuoting = computed(() => (isSettle.value ? diningStore.isQuoting : orderStore.isQuoting));
const isSubmitting = computed(() => (isSettle.value ? diningStore.isSubmitting : orderStore.isSubmitting));
const activeError = computed(() => (isSettle.value ? diningStore.error : orderStore.error));

const panel = ref<HTMLElement | null>(null);
const idempotencyKey = ref(newIdempotencyKey());
const isSplit = ref(false);
const multiTender = ref(false);
const paymentMode = ref<'manual' | 'dynamic'>('manual');

const drafts = ref<PaymentDraft[]>([]);

useModalFocus(panel, () => props.isOpen, {
  canClose: () => !isSubmitting.value,
  onClose: () => close(),
});

const safeMinor = (value: string): bigint => {
  try {
    return toMinorUnits(value.trim() === '' ? '0' : value);
  } catch {
    return 0n;
  }
};

const quote = computed(() => (isSettle.value ? diningStore.drawerQuote : orderStore.quote));
const policy = computed(() => quote.value?.payment_policy ?? null);
const qrisMode = computed(() => policy.value?.qris_mode ?? 'manual_static');
const supportsDynamicQris = computed(
  () => qrisMode.value === 'dynamic_gateway' || qrisMode.value === 'both',
);
const isDynamicPayment = computed(
  () => !multiTender.value && supportsDynamicQris.value && paymentMode.value === 'dynamic',
);
const billVersion = computed(
  () => props.billVersion ?? diningStore.quote?.bill_version ?? diningStore.activeBill?.version ?? 0,
);
const isAggregator = computed(() => quote.value?.channel.type === 'aggregator');
const grandTotalMinor = computed(() => (quote.value ? safeMinor(quote.value.grand_total) : 0n));
const roundingMode = computed<CashRoundingMode>(
  () => (policy.value?.cash_rounding_mode ?? 'none') as CashRoundingMode,
);
const maxLines = computed(() => policy.value?.max_split_payments ?? 4);

const multiAppliedMinor = computed(() =>
  drafts.value.reduce((sum: bigint, line) => sum + safeMinor(line.amount), 0n),
);

const multiRemainingMinor = computed(() => {
  const remaining = grandTotalMinor.value - multiAppliedMinor.value;
  return remaining > 0n ? remaining : 0n;
});

const multiCashChangeMinor = computed(() => {
  const cash = cashDraft.value;
  if (!cash) return 0n;
  const received = safeMinor(cash.cashReceived);
  const applied = safeMinor(cash.amount);
  return received > applied ? received - applied : 0n;
});

const cashDraft = computed(() => drafts.value.find((line) => line.method === 'cash') ?? null);

const nonCashMinor = computed(() =>
  drafts.value
    .filter((line) => line.method !== 'cash')
    .reduce((sum: bigint, line) => sum + safeMinor(line.amount), 0n),
);

const cashRemainderMinor = computed(() => {
  const remainder = grandTotalMinor.value - nonCashMinor.value;

  return remainder > 0n ? remainder : 0n;
});

const cashRounding = computed(() =>
  calculateCashRounding(fromMinorUnits(cashRemainderMinor.value), roundingMode.value),
);

const roundedCashMinor = computed(() => safeMinor(cashRounding.value.roundedAmount));

const changeMinor = computed(() => {
  if (cashDraft.value === null) return 0n;

  const received = safeMinor(cashDraft.value.cashReceived);

  return received > roundedCashMinor.value ? received - roundedCashMinor.value : 0n;
});

const referenceRequired = (method: PaymentMethod): boolean => {
  if (method === 'edc_debit' || method === 'edc_credit') return policy.value?.require_reference_for_edc ?? false;
  if (method === 'bank_transfer') return policy.value?.require_reference_for_transfer ?? false;

  return false;
};

const canPay = computed(() => {
  if (quote.value === null || isSubmitting.value || isQuoting.value) return false;
  if (drafts.value.length === 0 || drafts.value.length > maxLines.value) return false;
  if (isAggregator.value) return (drafts.value[0]?.reference.trim().length ?? 0) > 0;

  if (multiTender.value) {
    if (isOfflineMode.value) return false;
    if (multiAppliedMinor.value <= 0n || multiAppliedMinor.value > grandTotalMinor.value) return false;
    if (drafts.value.some((line) => safeMinor(line.amount) <= 0n)) return false;
    const cashLine = cashDraft.value;
    if (cashLine !== null && safeMinor(cashLine.cashReceived) < safeMinor(cashLine.amount)) return false;
    return drafts.value.every((line) => !referenceRequired(line.method) || line.reference.trim() !== '');
  }

  const cash = cashDraft.value;
  const nonCash = nonCashMinor.value;

  if (drafts.value.some((line) => line.method !== 'cash' && safeMinor(line.amount) <= 0n)) return false;
  if (!isSplit.value) {
    // A single line is either cash (rounded) or exact non-cash.
    if (cash !== null) {
      return safeMinor(cash.cashReceived) >= roundedCashMinor.value
        && nonCash < grandTotalMinor.value;
    }

    return nonCash === grandTotalMinor.value;
  }

  if (cash !== null) {
    if (nonCash >= grandTotalMinor.value) return false;
    if (safeMinor(cash.cashReceived) < roundedCashMinor.value) return false;
  } else if (nonCash !== grandTotalMinor.value) {
    return false;
  }

  return drafts.value.every((line) => !referenceRequired(line.method) || line.reference.trim() !== '');
});

const allowedMethods = computed<PaymentMethod[]>(() => {
  const methods = (policy.value?.enabled_payment_methods ?? ['cash']) as PaymentMethod[];

  if (isOfflineMode.value) {
    const offlineMethods: PaymentMethod[] = ['cash', 'edc_debit', 'edc_credit'];
    return methods.filter((method) => offlineMethods.includes(method));
  }

  return methods;
});

const newDraft = (method: PaymentMethod = 'cash'): PaymentDraft => ({
  method,
  amount: '',
  cashReceived: '',
  reference: '',
  issuer: '',
  last4: '',
});

const resetDrafts = (): void => {
  drafts.value = isAggregator.value
    ? [newDraft('external_aggregator')]
    : [newDraft(isOfflineMode.value ? (allowedMethods.value[0] ?? 'cash') : 'cash')];
};

const addLine = (): void => {
  if (drafts.value.length >= maxLines.value) return;

  const usedCash = drafts.value.some((line) => line.method === 'cash');
  const method = allowedMethods.value.find((candidate) => candidate !== 'cash' || !usedCash) ?? 'qris';
  drafts.value.push(newDraft(method));
};

const removeLine = (index: number): void => {
  drafts.value.splice(index, 1);
};

const toggleMultiTender = (checked: boolean): void => {
  if (isSubmitting.value || isOfflineMode.value) return;
  multiTender.value = checked;
  isSplit.value = false;
  resetDrafts();
};

const fillRemainingCash = (): void => {
  if (cashDraft.value === null) {
    drafts.value.push(newDraft('cash'));
    return;
  }

  cashDraft.value.cashReceived = fromMinorUnits(roundedCashMinor.value);
};

const formatMoney = (value: bigint): string => formatRupiah(value);

const submit = async (createQrisAfter = false): Promise<void> => {
  if (!canPay.value || quote.value === null) return;

  const payments: CheckoutPaymentLine[] = drafts.value.map((line) => ({
    payment_method: line.method,
    amount: line.method === 'cash'
      ? (multiTender.value ? fromMinorUnits(safeMinor(line.amount)) : cashRounding.value.roundedAmount)
      : fromMinorUnits(safeMinor(line.amount)),
    cash_received: line.method === 'cash'
      ? fromMinorUnits(safeMinor(multiTender.value && line.cashReceived.trim() === '' ? line.amount : line.cashReceived))
      : null,
    reference_number: line.method === 'cash' ? null : line.reference.trim() || null,
    issuer_label: line.method === 'cash' ? null : line.issuer.trim() || null,
    card_last4:
      line.method === 'edc_debit' || line.method === 'edc_credit' ? line.last4.trim() || null : null,
    external_reference: line.method === 'external_aggregator' ? line.reference.trim() : null,
  }));

  if (isOfflineMode.value) {
    const offlineOrder = await orderStore.checkoutOffline(
      payments,
      idempotencyKey.value,
      roundingMode.value,
      props.lines,
    );

    if (offlineOrder !== null) {
      emit('offline-paid', offlineOrder);
      return;
    }

    reactToError();
    return;
  }

  const order = isSettle.value && props.openBillId !== null && props.openBillId !== undefined
    ? await diningStore.settle(
        props.openBillId,
        payments,
        quote.value.grand_total,
        roundingMode.value,
        idempotencyKey.value,
      )
    : await orderStore.checkout(payments, idempotencyKey.value, roundingMode.value);

  if (order !== null) {
    if (multiTender.value && order.status === 'partially_paid') {
      let finalOrder = order;

      if (createQrisAfter && safeMinor(order.remaining_amount ?? '0') > 0n) {
        const leg = await orderStore.addPayment(
          order.id,
          { payment_method: 'qris_dynamic', amount: order.remaining_amount },
          newIdempotencyKey(),
        );

        if (leg !== null) {
          finalOrder = leg.order;
          if (leg.openDrawer) emit('open-drawer');
        } else {
          reactToError();
        }
      }

      emit('partial-opened', finalOrder);
      return;
    }

    emit('paid', order);
    return;
  }

  // Network loss mid-checkout: queue the same client_order_uuid locally
  // instead of silently losing the money already taken.
  if (!isSettle.value && orderStore.lastNetworkFailure) {
    const offlineOrder = await orderStore.checkoutOffline(
      payments,
      idempotencyKey.value,
      roundingMode.value,
      props.lines,
    );

    if (offlineOrder !== null) {
      emit('offline-paid', offlineOrder);
      return;
    }
  }

  reactToError();
};

const reactToError = (code?: string): void => {
  const resolved = code ?? activeError.value?.code;

  if (resolved === 'no_open_shift' || resolved === 'shift_not_open') {
    emit('shift-ended', resolved);
  } else if (resolved === 'grace_period_exhausted') {
    emit('grace-exhausted');
  } else if (resolved === 'catalog_changed') {
    emit('catalog-changed');
  }
};

const selectPaymentMode = (mode: 'manual' | 'dynamic'): void => {
  if (isSubmitting.value) return;
  paymentMode.value = mode;
};

const applyDefaultPaymentMode = (): void => {
  if (props.resumeIntentUuid) {
    paymentMode.value = 'dynamic';
    return;
  }

  if (isOfflineMode.value) {
    paymentMode.value = 'manual';
    return;
  }

  paymentMode.value = qrisMode.value === 'dynamic_gateway' ? 'dynamic' : 'manual';
};

const close = (): void => {
  if (isSubmitting.value) return;
  emit('close');
};

watch(
  () => props.isOpen,
  async (isOpen) => {
    if (!isOpen) {
      if (isSettle.value) {
        diningStore.resetCheckout();
      } else {
        orderStore.resetCheckout();
      }
      return;
    }

    idempotencyKey.value = newIdempotencyKey();

    const loaded = isSettle.value
      ? props.openBillId !== null && props.openBillId !== undefined && await diningStore.loadQuote(props.openBillId)
      : props.channelId !== null && props.lines.length > 0 && await orderStore.loadQuote(props.channelId, props.lines);

    if (loaded) {
      isSplit.value = false;
      multiTender.value = false;
      resetDrafts();
      applyDefaultPaymentMode();
      const cashDraft = drafts.value.find((line) => line.method === 'cash');
      if (cashDraft) {
        cashDraft.cashReceived = cashRounding.value.roundedAmount;
      }
    }

    reactToError();
  },
  { immediate: true },
);
</script>

<template>
  <Teleport to="body">
    <div
      v-if="isOpen"
      class="fixed inset-0 z-[150] flex justify-end bg-black/40 backdrop-blur-sm"
      @click.self="close"
    >
      <div
        ref="panel"
        role="dialog"
        aria-modal="true"
        aria-labelledby="checkout-title"
        tabindex="-1"
        class="flex h-full w-full max-w-md flex-col bg-surface shadow-2xl outline-none"
      >
        <header class="flex items-center justify-between gap-3 border-b border-custom-border/50 p-5">
          <div>
            <h2 id="checkout-title" class="text-sm font-bold">Review &amp; Payment</h2>
            <p class="mt-0.5 text-[11px] text-text-secondary">{{ quote?.channel.name ?? 'Preparing bill...' }}</p>
          </div>
          <button type="button" class="rounded-xl border border-custom-border px-3 py-1.5 text-[11px] font-semibold hover:bg-white/60 disabled:opacity-40" :disabled="isSubmitting" @click="close">
            Close
          </button>
        </header>

        <div class="flex-1 space-y-4 overflow-y-auto p-5">
          <div
            v-if="isOfflineMode"
            data-testid="checkout-offline-banner"
            class="rounded-xl border border-warning/30 bg-warning/10 p-3 text-[11px] font-semibold text-warning"
          >
            Mode Offline — hanya Tunai dan EDC manual. Transaksi disimpan aman di antrean perangkat.
          </div>

          <div v-if="isQuoting" class="py-16 text-center text-sm text-text-secondary">
            Calculating the bill...
          </div>

          <AlertBanner v-if="activeError" :message="activeError.message" :type="activeError.code === 'insufficient_stock' ? 'error' : 'warning'" />

          <div v-if="activeError?.changes?.length" class="space-y-1 rounded-xl border border-warning/30 bg-warning/5 p-3 text-[11px] text-warning">
            <p class="font-bold">Menu changes detected:</p>
            <ul class="list-disc space-y-0.5 pl-4">
              <li v-for="(change, index) in activeError.changes" :key="index">
                {{ change.type }}
                <template v-if="change.reason">({{ change.reason }})</template>
                <template v-if="change.expected_unit_price"> · {{ change.expected_unit_price }} → {{ change.current_unit_price }}</template>
              </li>
            </ul>
          </div>

          <div v-if="activeError?.stockShortages?.length" class="space-y-1 rounded-xl border border-error/30 bg-error/5 p-3 text-[11px] text-error">
            <p class="font-bold">Bahan tidak mencukupi:</p>
            <ul class="list-disc space-y-0.5 pl-4">
              <li v-for="shortage in activeError.stockShortages" :key="shortage.sku">
                {{ shortage.raw_material_name }} ({{ shortage.sku }})
              </li>
            </ul>
          </div>

          <template v-if="quote">
            <section class="space-y-2 rounded-xl border border-custom-border p-4 text-xs">
              <h3 class="mb-2 text-sm font-bold">Bill</h3>
              <div class="flex justify-between"><span class="text-text-secondary">Subtotal</span><span class="tabular-nums">{{ formatRupiah(toMinorUnits(quote.subtotal_amount)) }}</span></div>
              <div v-if="quote.service_charge_amount !== '0.00'" class="flex justify-between"><span class="text-text-secondary">Service charge</span><span class="tabular-nums">{{ formatRupiah(toMinorUnits(quote.service_charge_amount)) }}</span></div>
              <div v-if="quote.tax_amount !== '0.00'" class="flex justify-between"><span class="text-text-secondary">Tax{{ quote.tax_inclusive ? ' (included)' : '' }}</span><span class="tabular-nums">{{ formatRupiah(toMinorUnits(quote.tax_amount)) }}</span></div>
              <div v-if="quote.rounding_amount !== '0.00'" class="flex justify-between"><span class="text-text-secondary">Rounding</span><span class="tabular-nums">{{ formatRupiah(toMinorUnits(quote.rounding_amount)) }}</span></div>
              <div class="flex justify-between border-t border-custom-border/50 pt-2 font-black"><span>Tagihan</span><span class="tabular-nums" data-testid="checkout-grand-total">{{ formatMoney(grandTotalMinor) }}</span></div>
            </section>

            <section class="space-y-3 rounded-xl border border-custom-border p-4 text-xs">
              <h3 class="text-sm font-bold">Items</h3>
              <div v-for="(item, index) in quote.items" :key="index" class="space-y-1">
                <div class="flex justify-between gap-2">
                  <span class="font-semibold">
                    {{ item.product_name }} · {{ item.variant_name }} × {{ item.quantity }}
                  </span>
                  <span class="tabular-nums">{{ formatRupiah(toMinorUnits(item.line_subtotal)) }}</span>
                </div>
                <p v-if="item.modifiers.length" class="text-[10px] text-text-secondary">
                  {{ item.modifiers.map((modifier) => modifier.option_name).join(', ') }}
                </p>
              </div>
            </section>

            <section class="space-y-3 rounded-xl border border-custom-border p-4 text-xs">
              <div class="flex flex-wrap items-center justify-between gap-2">
                <h3 class="text-sm font-bold">Pembayaran</h3>
                <div class="flex flex-wrap items-center gap-3">
                  <label v-if="!isAggregator && !isDynamicPayment && !multiTender" class="flex items-center gap-1 text-[11px] font-semibold">
                    <input v-model="isSplit" type="checkbox" data-testid="split-toggle" @change="resetDrafts" />
                    Bayar Campuran
                  </label>
                  <label
                    v-if="!isAggregator"
                    class="flex items-center gap-1 text-[11px] font-semibold"
                    :class="isOfflineMode ? 'opacity-50' : ''"
                  >
                    <input
                      type="checkbox"
                      data-testid="multi-tender-toggle"
                      :checked="multiTender"
                      :disabled="isOfflineMode || isSubmitting"
                      @change="toggleMultiTender(($event.target as HTMLInputElement).checked)"
                    />
                    Bayar Campuran (Multi-Tender)
                  </label>
                </div>
              </div>
              <p v-if="isOfflineMode" data-testid="multi-tender-offline-hint" class="text-[10px] font-semibold text-text-secondary">
                Bayar Campuran (Multi-Tender) hanya tersedia saat online.
              </p>

              <div v-if="qrisMode === 'both'" class="grid grid-cols-2 gap-2" data-testid="payment-mode-tabs">
                <button
                  type="button"
                  data-testid="payment-mode-manual"
                  class="rounded-xl border px-3 py-2 text-[11px] font-semibold disabled:opacity-40"
                  :class="paymentMode === 'manual' ? 'border-primary bg-primary/10 text-primary' : 'border-custom-border'"
                  :disabled="isSubmitting"
                  @click="selectPaymentMode('manual')"
                >
                  Pembayaran Manual
                </button>
                <button
                  type="button"
                  data-testid="payment-mode-dynamic"
                  class="rounded-xl border px-3 py-2 text-[11px] font-semibold disabled:opacity-40"
                  :class="paymentMode === 'dynamic' ? 'border-primary bg-primary/10 text-primary' : 'border-custom-border'"
                  :disabled="isSubmitting || isOfflineMode"
                  :title="isOfflineMode ? 'Butuh koneksi internet' : undefined"
                  @click="selectPaymentMode('dynamic')"
                >
                  QRIS Dinamis
                </button>
              </div>
              <p
                v-if="isOfflineMode && qrisMode === 'both'"
                data-testid="qris-offline-hint"
                class="text-[10px] font-semibold text-text-secondary"
              >
                QRIS Dinamis butuh koneksi internet.
              </p>

              <QrisPaymentPanel
                v-if="isDynamicPayment"
                :quote="quote"
                :mode="isSettle ? 'settle-open-bill' : 'checkout'"
                :open-bill-id="props.openBillId ?? null"
                :bill-version="billVersion"
                :resume-intent-uuid="props.resumeIntentUuid ?? null"
                @paid="emit('paid', $event)"
                @error-code="reactToError"
                @catalog-changed="emit('catalog-changed')"
              />

              <!-- Aggregator: single external reference -->
              <template v-else-if="isAggregator">
                <label v-if="drafts[0]" class="block">
                  <span class="text-[11px] font-semibold">External reference</span>
                  <input v-model="drafts[0].reference" maxlength="64" placeholder="e.g. GOFOOD-123" class="mt-1 w-full rounded-xl border border-custom-border bg-white/60 px-3 py-2 text-sm" />
                </label>
              </template>

              <!-- Direct: one or many lines -->
              <template v-else>
                <template v-if="multiTender">
                  <div class="rounded-xl bg-background/60 p-3 text-[11px]" data-testid="multi-tender-summary">
                    <div class="flex justify-between"><span class="text-text-secondary">Sisa Tagihan</span><span class="font-bold tabular-nums" data-testid="multi-tender-remaining">{{ formatMoney(multiRemainingMinor) }}</span></div>
                    <div class="flex justify-between"><span class="text-text-secondary">Total leg dicatat</span><span class="tabular-nums">{{ formatMoney(multiAppliedMinor) }}</span></div>
                    <div v-if="cashDraft" class="flex justify-between font-bold text-success"><span>Kembalian Tunai</span><span class="tabular-nums" data-testid="multi-tender-change">{{ formatMoney(multiCashChangeMinor) }}</span></div>
                  </div>

                  <div v-for="(line, index) in drafts" :key="`multi-${index}`" :data-testid="`multi-payment-line-${index}`" class="space-y-2 rounded-xl border border-custom-border p-3">
                    <div class="flex items-center justify-between">
                      <select v-model="line.method" :data-testid="`multi-payment-method-${index}`" class="rounded-lg border border-custom-border bg-surface px-2 py-1 text-xs">
                        <option v-for="method in allowedMethods.filter((item) => item !== 'qris')" :key="method" :value="method" :disabled="method === 'cash' && drafts.some((row, rowIndex) => rowIndex !== index && row.method === 'cash')">
                          {{ method }}
                        </option>
                      </select>
                      <button v-if="drafts.length > 1" type="button" class="text-[10px] font-semibold text-error" @click="removeLine(index)">
                        Hapus
                      </button>
                    </div>

                    <label class="block text-[11px]">
                      <span class="font-semibold">{{ line.method === 'cash' ? 'Nominal diterapkan' : 'Nominal' }}</span>
                      <input v-model="line.amount" :data-testid="`multi-payment-amount-${index}`" inputmode="decimal" class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-2 py-1 tabular-nums" />
                    </label>

                    <label v-if="line.method === 'cash'" class="block text-[11px]">
                      <span class="font-semibold">Uang diterima</span>
                      <input v-model="line.cashReceived" data-testid="multi-cash-received" inputmode="decimal" class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-2 py-1 tabular-nums" />
                    </label>

                    <template v-if="line.method !== 'cash'">
                      <label class="block text-[11px]">
                        <span class="font-semibold">Referensi {{ referenceRequired(line.method) ? '(wajib)' : '(opsional)' }}</span>
                        <input v-model="line.reference" maxlength="64" :data-testid="`multi-payment-reference-${index}`" class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-2 py-1" />
                      </label>
                      <label v-if="line.method === 'edc_debit' || line.method === 'edc_credit'" class="block text-[11px]">
                        <span class="font-semibold">4 digit terakhir kartu</span>
                        <input v-model="line.last4" maxlength="4" inputmode="numeric" class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-2 py-1" />
                      </label>
                    </template>
                  </div>

                  <button
                    v-if="drafts.length < maxLines"
                    type="button"
                    class="w-full rounded-xl border border-dashed border-custom-border px-3 py-2 text-[11px] font-semibold hover:bg-white/60"
                    data-testid="multi-add-payment-line"
                    @click="addLine"
                  >
                    + Tambah Metode
                  </button>

                  <button
                    v-if="multiRemainingMinor > 0n && multiAppliedMinor > 0n"
                    type="button"
                    class="w-full rounded-xl border border-primary bg-primary/10 px-3 py-2 text-[11px] font-bold text-primary disabled:opacity-40"
                    data-testid="pay-qris-remaining"
                    :disabled="isSubmitting"
                    @click="submit(true)"
                  >
                    Buat QRIS Sisa {{ formatMoney(multiRemainingMinor) }}
                  </button>
                </template>

                <template v-else>
                <div class="rounded-xl bg-background/60 p-3 text-[11px]">
                  <div class="flex justify-between"><span class="text-text-secondary">Sisa tunai</span><span class="tabular-nums">{{ formatMoney(cashRemainderMinor) }}</span></div>
                  <div class="flex justify-between"><span class="text-text-secondary">Pembulatan tunai ({{ roundingMode }})</span><span class="tabular-nums">{{ formatRupiah(toMinorUnits(cashRounding.roundingAmount)) }}</span></div>
                  <div class="flex justify-between font-bold"><span>Tunai dibayar</span><span class="tabular-nums">{{ formatRupiah(roundedCashMinor) }}</span></div>
                  <div v-if="cashDraft" class="flex justify-between font-bold text-success"><span>Kembalian</span><span class="tabular-nums">{{ formatMoney(changeMinor) }}</span></div>
                </div>

                <div v-for="(line, index) in drafts" :key="index" :data-testid="`payment-line-${index}`" class="space-y-2 rounded-xl border border-custom-border p-3">
                  <div class="flex items-center justify-between">
                    <select v-model="line.method" :data-testid="`payment-method-select-${index}`" class="rounded-lg border border-custom-border bg-surface px-2 py-1 text-xs">
                      <option v-for="method in allowedMethods" :key="method" :value="method" :disabled="method === 'cash' && drafts.some((row, rowIndex) => rowIndex !== index && row.method === 'cash')">
                        {{ method }}
                      </option>
                    </select>
                    <button v-if="isSplit" type="button" class="text-[10px] font-semibold text-error" @click="removeLine(index)">
                      Hapus
                    </button>
                  </div>

                  <label v-if="line.method === 'cash'" class="block text-[11px]">
                    <span class="font-semibold">Uang diterima</span>
                    <input v-model="line.cashReceived" data-testid="cash-received" inputmode="decimal" class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-2 py-1 tabular-nums" />
                    <button type="button" class="mt-1 text-[10px] font-semibold text-primary" @click="fillRemainingCash">
                      Isi tunai pas
                    </button>
                  </label>

                  <label v-else class="block text-[11px]">
                    <span class="font-semibold">Nominal</span>
                    <input v-model="line.amount" data-testid="payment-amount" inputmode="decimal" class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-2 py-1 tabular-nums" />
                  </label>

                  <template v-if="line.method !== 'cash'">
                    <label class="block text-[11px]">
                      <span class="font-semibold">
                        Referensi {{ referenceRequired(line.method) ? '(wajib)' : '(opsional)' }}
                      </span>
                      <input v-model="line.reference" maxlength="64" class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-2 py-1" />
                    </label>
                    <label class="block text-[11px]">
                      <span class="font-semibold">Penerbit (opsional)</span>
                      <input v-model="line.issuer" maxlength="32" class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-2 py-1" />
                    </label>
                    <label v-if="line.method === 'edc_debit' || line.method === 'edc_credit'" class="block text-[11px]">
                      <span class="font-semibold">4 digit terakhir kartu</span>
                      <input v-model="line.last4" maxlength="4" inputmode="numeric" class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-2 py-1" />
                      <span class="text-[10px] text-error">Jangan masukkan nomor kartu 16 digit.</span>
                    </label>
                  </template>
                </div>

                <button
                  v-if="isSplit && drafts.length < maxLines"
                  type="button"
                  class="w-full rounded-xl border border-dashed border-custom-border px-3 py-2 text-[11px] font-semibold hover:bg-white/60"
                  data-testid="add-payment-line"
                  @click="addLine"
                >
                  + Tambah Baris Pembayaran
                </button>
                </template>
              </template>
            </section>
          </template>
        </div>

        <footer v-if="!isDynamicPayment" class="border-t border-custom-border/50 p-5">
          <button
            type="button"
            class="w-full rounded-xl bg-primary px-4 py-3 text-xs font-bold text-surface disabled:opacity-40"
            data-testid="submit-payment"
            :disabled="!canPay"
            @click="submit(false)"
          >
            {{
              isSubmitting
                ? 'Processing...'
                : multiTender && multiRemainingMinor > 0n
                  ? 'Simpan Sesi Pembayaran'
                  : 'Selesaikan Pembayaran'
            }}
          </button>
        </footer>
      </div>
    </div>
  </Teleport>
</template>
