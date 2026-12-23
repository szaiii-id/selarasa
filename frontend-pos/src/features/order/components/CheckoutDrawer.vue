<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useOrderStore } from '@/features/order/stores/orderStore';
import { newIdempotencyKey } from '@shared/utils/idempotencyKey';
import AlertBanner from '@/shared/components/common/AlertBanner.vue';
import { formatRupiah, fromMinorUnits, toMinorUnits } from '@shared/utils/money';
import { useModalFocus } from '@shared/composables/useModalFocus';
import type { CartLine } from '@/features/cashier/stores/cartStore';
import type { CheckoutPayment, PosOrder } from '@shared/types/order';

const props = defineProps<{
  isOpen: boolean;
  channelId: number | null;
  lines: CartLine[];
}>();

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'paid', order: PosOrder): void;
  (e: 'catalog-changed'): void;
  (e: 'shift-ended', code: 'no_open_shift' | 'shift_not_open'): void;
  (e: 'grace-exhausted'): void;
}>();

const orderStore = useOrderStore();

const panel = ref<HTMLElement | null>(null);
const cashReceived = ref('');
const externalReference = ref('');
const idempotencyKey = ref(newIdempotencyKey());

useModalFocus(panel, () => props.isOpen, {
  canClose: () => !orderStore.isSubmitting,
  onClose: () => close(),
});

const quote = computed(() => orderStore.quote);
const isCash = computed(() => quote.value?.channel.type === 'direct');
const totalMinor = computed(() => (quote.value ? toMinorUnits(quote.value.grand_total) : 0n));

const cashMinor = computed(() => {
  const value = cashReceived.value.trim();
  if (!/^\d+(\.\d{1,2})?$/.test(value)) return 0n;

  try {
    return toMinorUnits(value);
  } catch {
    return 0n;
  }
});

const changeMinor = computed(() =>
  cashMinor.value > totalMinor.value ? cashMinor.value - totalMinor.value : 0n,
);

const canPay = computed(() => {
  if (quote.value === null || orderStore.isSubmitting || orderStore.isQuoting) return false;
  if (isCash.value) return cashMinor.value >= totalMinor.value;

  const reference = externalReference.value.trim();

  return reference.length > 0 && reference.length <= 64;
});

/** Exact amount first, then the next round cash denominations. */
const quickAmounts = computed(() => {
  if (!isCash.value || quote.value === null) return [];

  const total = totalMinor.value;
  const candidates = new Set<bigint>([total, 100000n]);

  for (const step of [50000n, 100000n]) {
    candidates.add(((total + step - 1n) / step) * step);
  }

  return [...candidates]
    .filter((value) => value >= total)
    .sort((a, b) => (a < b ? -1 : a > b ? 1 : 0))
    .slice(0, 4)
    .map((value) => fromMinorUnits(value));
});

const reactToError = (): void => {
  const code = orderStore.error?.code;

  if (code === 'no_open_shift' || code === 'shift_not_open') {
    emit('shift-ended', code);
  } else if (code === 'grace_period_exhausted') {
    emit('grace-exhausted');
  } else if (code === 'catalog_changed') {
    emit('catalog-changed');
  }
};

const close = (): void => {
  if (orderStore.isSubmitting) return;
  emit('close');
};

const submit = async (): Promise<void> => {
  if (!canPay.value || quote.value === null) return;

  const payment: CheckoutPayment = isCash.value
    ? { method: 'cash', cash_received: fromMinorUnits(cashMinor.value) }
    : { method: 'external_aggregator', external_reference: externalReference.value.trim() };

  const order = await orderStore.checkout(payment, idempotencyKey.value);

  if (order !== null) {
    emit('paid', order);
    return;
  }

  reactToError();
};

watch(
  () => props.isOpen,
  async (isOpen) => {
    if (!isOpen) {
      orderStore.resetCheckout();
      return;
    }

    idempotencyKey.value = newIdempotencyKey();
    cashReceived.value = '';
    externalReference.value = '';

    if (props.channelId === null || props.lines.length === 0) return;

    const loaded = await orderStore.loadQuote(props.channelId, props.lines);

    if (loaded && orderStore.quote !== null) {
      cashReceived.value = orderStore.quote.grand_total;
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
        class="h-full w-full max-w-md bg-surface shadow-2xl flex flex-col outline-none animate-slide-in"
      >
        <!-- Header -->
        <header class="p-5 border-b border-custom-border/50 flex items-center justify-between gap-3">
          <div>
            <h2 id="checkout-title" class="text-sm font-bold">Review &amp; Payment</h2>
            <p class="text-[11px] text-text-secondary mt-0.5">
              {{ quote?.channel.name ?? 'Preparing bill...' }}
            </p>
          </div>
          <button
            type="button"
            class="rounded-xl border border-custom-border px-3 py-1.5 text-[11px] font-semibold hover:bg-white/60 disabled:opacity-40"
            :disabled="orderStore.isSubmitting"
            @click="close"
          >
            Close
          </button>
        </header>

        <div class="flex-1 overflow-y-auto p-5 space-y-4">
          <!-- Loading -->
          <div v-if="orderStore.isQuoting" class="py-16 text-center text-sm text-text-secondary">
            Calculating the bill...
          </div>

          <!-- Error -->
          <AlertBanner
            v-if="orderStore.error"
            :message="orderStore.error.message"
            :type="orderStore.error.code === 'insufficient_stock' ? 'error' : 'warning'"
          />

          <!-- Catalog changes -->
          <div
            v-if="orderStore.error?.changes?.length"
            class="rounded-xl border border-warning/30 bg-warning/5 p-3 text-[11px] text-warning space-y-1"
          >
            <p class="font-bold">Menu changes detected:</p>
            <ul class="list-disc pl-4 space-y-0.5">
              <li v-for="(change, index) in orderStore.error.changes" :key="index">
                {{ change.type }}
                <template v-if="change.reason">({{ change.reason }})</template>
                <template v-if="change.variant_id"> · variant #{{ change.variant_id }}</template>
                <template v-if="change.expected_unit_price">
                  · {{ change.expected_unit_price }} → {{ change.current_unit_price }}
                </template>
              </li>
            </ul>
          </div>

          <!-- Stock shortages -->
          <div
            v-if="orderStore.error?.stockShortages?.length"
            class="rounded-xl border border-error/30 bg-error/5 p-3 text-[11px] text-error space-y-1"
          >
            <p class="font-bold">Bahan tidak mencukupi:</p>
            <ul class="list-disc pl-4 space-y-0.5">
              <li v-for="shortage in orderStore.error.stockShortages" :key="shortage.sku">
                {{ shortage.raw_material_name }} ({{ shortage.sku }})
              </li>
            </ul>
          </div>

          <!-- Quote -->
          <template v-if="quote">
            <section class="rounded-xl border border-custom-border p-4 space-y-2 text-xs">
              <h3 class="font-bold text-sm mb-2">Bill</h3>
              <div class="flex justify-between">
                <span class="text-text-secondary">Subtotal</span>
                <span class="tabular-nums">{{ formatRupiah(toMinorUnits(quote.subtotal_amount)) }}</span>
              </div>
              <div v-if="quote.service_charge_amount !== '0.00'" class="flex justify-between">
                <span class="text-text-secondary">Service charge</span>
                <span class="tabular-nums">{{ formatRupiah(toMinorUnits(quote.service_charge_amount)) }}</span>
              </div>
              <div v-if="quote.tax_amount !== '0.00'" class="flex justify-between">
                <span class="text-text-secondary">
                  Tax{{ quote.tax_inclusive ? ' (included)' : '' }}
                </span>
                <span class="tabular-nums">{{ formatRupiah(toMinorUnits(quote.tax_amount)) }}</span>
              </div>
              <div v-if="quote.rounding_amount !== '0.00'" class="flex justify-between">
                <span class="text-text-secondary">Rounding</span>
                <span class="tabular-nums">{{ formatRupiah(toMinorUnits(quote.rounding_amount)) }}</span>
              </div>
              <div class="flex justify-between border-t border-custom-border/50 pt-2 font-black">
                <span>Total</span>
                <span class="tabular-nums">{{ formatRupiah(totalMinor) }}</span>
              </div>
            </section>

            <section class="rounded-xl border border-custom-border p-4 space-y-3 text-xs">
              <h3 class="font-bold text-sm">Items</h3>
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

            <!-- Cash payment -->
            <section v-if="isCash" class="rounded-xl border border-custom-border p-4 space-y-3 text-xs">
              <h3 class="font-bold text-sm">Cash</h3>

              <div class="flex flex-wrap gap-2">
                <button
                  v-for="amount in quickAmounts"
                  :key="amount"
                  type="button"
                  class="rounded-lg border border-custom-border px-3 py-1.5 text-[11px] font-semibold tabular-nums hover:bg-white/60"
                  @click="cashReceived = amount"
                >
                  {{ formatRupiah(toMinorUnits(amount)) }}
                </button>
              </div>

              <label class="block">
                <span class="text-[11px] font-semibold">Cash received</span>
                <input
                  v-model="cashReceived"
                  inputmode="decimal"
                  class="mt-1 w-full rounded-xl border border-custom-border bg-white/60 px-3 py-2 text-sm tabular-nums"
                />
              </label>

              <div class="flex justify-between font-bold">
                <span>Change</span>
                <span class="tabular-nums" :class="cashMinor < totalMinor ? 'text-error' : 'text-success'">
                  {{ formatRupiah(changeMinor) }}
                </span>
              </div>
            </section>

            <!-- Aggregator payment -->
            <section v-else class="rounded-xl border border-custom-border p-4 space-y-3 text-xs">
              <h3 class="font-bold text-sm">Aggregator payment</h3>

              <label class="block">
                <span class="text-[11px] font-semibold">External reference</span>
                <input
                  v-model="externalReference"
                  maxlength="64"
                  placeholder="e.g. GOFOOD-123"
                  class="mt-1 w-full rounded-xl border border-custom-border bg-white/60 px-3 py-2 text-sm"
                />
              </label>

              <p class="text-[10px] text-text-secondary">
                The aggregator collects the payment; the order is recorded at the exact total.
              </p>
            </section>
          </template>
        </div>

        <!-- Footer -->
        <footer class="p-5 border-t border-custom-border/50">
          <button
            type="button"
            class="w-full rounded-xl bg-primary px-4 py-3 text-xs font-bold text-surface disabled:opacity-40"
            :disabled="!canPay"
            @click="submit"
          >
            {{ orderStore.isSubmitting ? 'Processing...' : 'Pay & Finish' }}
          </button>
        </footer>
      </div>
    </div>
  </Teleport>
</template>

<style scoped>
.animate-slide-in {
  animation: slideIn 0.25s ease-out;
}
@keyframes slideIn {
  from {
    opacity: 0;
    transform: translateX(24px);
  }
  to {
    opacity: 1;
    transform: translateX(0);
  }
}
</style>
