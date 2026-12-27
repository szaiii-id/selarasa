<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import { orderApi } from '@/features/order/api/orderApi';
import { useAuthStore } from '@/shared/stores/authStore';
import { newIdempotencyKey } from '@shared/utils/idempotencyKey';
import { formatRupiah, fromMinorUnits, toMinorUnits } from '@shared/utils/money';
import { isApiError } from '@shared/utils/getErrorMessage';
import { useModalFocus } from '@shared/composables/useModalFocus';
import type { OrderPaymentSnapshot, PosOrder } from '@shared/types/order';

const props = defineProps<{
  isOpen: boolean;
  order: PosOrder | null;
}>();

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'refunded', payload: unknown): void;
}>();

const authStore = useAuthStore();
const panel = ref<HTMLElement | null>(null);
const isSubmitting = ref(false);
const errorMessage = ref<string | null>(null);

const totalAmount = ref('0.00');
const reason = ref('');
const allocations = reactive<Record<number, string>>({});
const selectedItems = reactive<Record<number, boolean>>({});
const restockItems = reactive<Record<number, boolean>>({});

const canRestock = computed(() =>
  ['admin', 'manager'].includes(authStore.user?.role ?? ''),
);

const postedPayments = computed<OrderPaymentSnapshot[]>(() =>
  (props.order?.payments ?? []).filter((payment) => payment.status !== 'voided'),
);

const offlineDeferred = computed(() => props.order?.inventory_deduction_status === 'deferred');

const safeMinor = (value: string): bigint => {
  try {
    return toMinorUnits(value.trim() === '' ? '0' : value);
  } catch {
    return 0n;
  }
};

const totalMinor = computed(() => safeMinor(totalAmount.value));

const allocationEntries = computed(() =>
  postedPayments.value.map((payment) => ({
    payment,
    amount: allocations[payment.id] ?? '',
    max: payment.applied_amount ?? payment.amount,
  })),
);

const allocatedMinor = computed(() =>
  allocationEntries.value.reduce((sum, entry) => sum + safeMinor(entry.amount), 0n),
);

const remainingToAllocateMinor = computed(() => {
  const remaining = totalMinor.value - allocatedMinor.value;
  return remaining > 0n ? remaining : 0n;
});

const allocationError = computed<string | null>(() => {
  if (totalMinor.value <= 0n) return 'Nominal refund harus lebih dari 0.';
  for (const entry of allocationEntries.value) {
    const amount = safeMinor(entry.amount);
    if (amount < 0n) return 'Alokasi tidak boleh negatif.';
    if (amount > safeMinor(entry.max)) {
      return `Alokasi ${entry.payment.payment_method.toUpperCase()} melebihi porsi leg.`;
    }
  }
  if (allocatedMinor.value !== totalMinor.value) {
    return 'Total alokasi per metode harus sama dengan nominal refund.';
  }
  return null;
});

const selectedItemIds = computed(() =>
  (props.order?.items ?? [])
    .filter((item) => selectedItems[item.id] !== false)
    .map((item) => item.id),
);

const itemAmounts = computed<Record<number, string>>(() => {
  const items = (props.order?.items ?? []).filter((item) => selectedItemIds.value.includes(item.id));
  const result: Record<number, string> = {};
  if (items.length === 0) return result;

  const totalWeight = items.reduce((sum, item) => sum + safeMinor(item.line_subtotal), 0n);
  let allocated = 0n;

  items.forEach((item, index) => {
    if (index === items.length - 1) {
      const remainder = totalMinor.value - allocated;
      result[item.id] = fromMinorUnits(remainder > 0n ? remainder : 0n);
      return;
    }

    const weight = safeMinor(item.line_subtotal);
    const share = totalWeight > 0n
      ? (totalMinor.value * weight) / totalWeight
      : 0n;
    result[item.id] = fromMinorUnits(share);
    allocated += share;
  });

  return result;
});

const restockAllowedFor = (itemId: number): boolean => {
  const item = props.order?.items.find((row) => row.id === itemId);
  return Boolean(item?.allow_restock_on_refund)
    && !offlineDeferred.value
    && selectedItems[itemId] !== false;
};

const restockRequestedIds = computed(() =>
  (props.order?.items ?? [])
    .filter((item) => canRestock.value && restockItems[item.id] && restockAllowedFor(item.id))
    .map((item) => item.id),
);

const canSubmit = computed(() =>
  props.order !== null
  && !isSubmitting.value
  && reason.value.trim().length > 0
  && allocationError.value === null
  && selectedItemIds.value.length > 0,
);

useModalFocus(panel, () => props.isOpen, {
  canClose: () => !isSubmitting.value,
  onClose: () => emit('close'),
});

const reset = (): void => {
  if (!props.order) return;
  totalAmount.value = props.order.grand_total;
  reason.value = '';
  errorMessage.value = null;
  for (const key of Object.keys(allocations)) delete allocations[Number(key)];
  for (const key of Object.keys(selectedItems)) delete selectedItems[Number(key)];
  for (const key of Object.keys(restockItems)) delete restockItems[Number(key)];

  const payments = postedPayments.value;
  payments.forEach((payment, index) => {
    allocations[payment.id] = payments.length === 1 && index === 0 ? props.order!.grand_total : '';
  });
  props.order.items.forEach((item) => {
    selectedItems[item.id] = true;
    restockItems[item.id] = false;
  });
};

watch(
  () => props.isOpen,
  (isOpen) => {
    if (isOpen) reset();
  },
  { immediate: true },
);

const allocateCashFirst = (): void => {
  let remaining = totalMinor.value;
  const orderPriority: Record<string, number> = {
    cash: 0,
    edc_debit: 1,
    edc_credit: 2,
    bank_transfer: 3,
    qris: 4,
    external_aggregator: 5,
  };
  const sorted = [...postedPayments.value].sort(
    (left, right) => (orderPriority[left.payment_method] ?? 9) - (orderPriority[right.payment_method] ?? 9),
  );

  sorted.forEach((payment) => {
    const cap = safeMinor(payment.applied_amount ?? payment.amount);
    const take = remaining < cap ? remaining : cap;
    allocations[payment.id] = take > 0n ? fromMinorUnits(take) : '';
    remaining -= take;
  });
};

const submit = async (): Promise<void> => {
  if (!props.order || !canSubmit.value) return;

  isSubmitting.value = true;
  errorMessage.value = null;

  const payload = {
    refund_type: totalMinor.value === safeMinor(props.order.grand_total) ? 'full' : 'partial',
    amount: fromMinorUnits(totalMinor.value),
    reason: reason.value.trim(),
    allocations: allocationEntries.value
      .filter((entry) => safeMinor(entry.amount) > 0n)
      .map((entry) => ({
        payment_id: entry.payment.id,
        amount: fromMinorUnits(safeMinor(entry.amount)),
      })),
    items: selectedItemIds.value.map((id) => ({
      order_item_id: id,
      quantity: props.order!.items.find((item) => item.id === id)?.quantity ?? 1,
      amount: itemAmounts.value[id] ?? '0.00',
    })),
    ...(restockRequestedIds.value.length > 0
      ? {
          restock_items: restockRequestedIds.value.map((id) => ({
            order_item_id: id,
            quantity: props.order!.items.find((item) => item.id === id)?.quantity ?? 1,
          })),
        }
      : {}),
  };

  try {
    const response = await orderApi.refundOrder(
      props.order.id,
      payload,
      newIdempotencyKey(),
    );
    emit('refunded', response.data);
    emit('close');
  } catch (error: unknown) {
    const data = isApiError(error)
      ? (error.response?.data as { message?: string; code?: string } | undefined)
      : undefined;
    errorMessage.value = data?.message ?? (error instanceof Error ? error.message : 'Refund gagal diproses.');
  } finally {
    isSubmitting.value = false;
  }
};
</script>

<template>
  <Teleport to="body">
    <div
      v-if="isOpen && order"
      class="fixed inset-0 z-[165] flex items-center justify-center bg-black/40 p-4 backdrop-blur-sm"
      @click.self="!isSubmitting && emit('close')"
    >
      <div
        ref="panel"
        role="dialog"
        aria-modal="true"
        aria-labelledby="refund-title"
        tabindex="-1"
        data-testid="order-refund-modal"
        class="max-h-[92vh] w-full max-w-lg overflow-y-auto rounded-2xl bg-surface p-6 shadow-2xl outline-none"
      >
        <div class="flex items-start justify-between gap-3">
          <div>
            <h2 id="refund-title" class="text-sm font-bold">Refund Order {{ order.order_number }}</h2>
            <p class="mt-0.5 text-[11px] text-text-secondary">
              Alokasikan refund per metode pembayaran asal.
            </p>
          </div>
          <button type="button" class="rounded-xl border border-custom-border px-3 py-1 text-[11px] font-semibold" :disabled="isSubmitting" @click="emit('close')">
            Tutup
          </button>
        </div>

        <p v-if="errorMessage" role="alert" class="mt-3 rounded-xl border border-error/30 bg-error/5 p-3 text-xs text-error">
          {{ errorMessage }}
        </p>

        <div class="mt-4 space-y-4 text-xs">
          <label class="block">
            <span class="font-semibold">Nominal refund</span>
            <input v-model="totalAmount" data-testid="refund-total-amount" inputmode="decimal" class="mt-1 w-full rounded-xl border border-custom-border bg-surface px-3 py-2 tabular-nums" />
          </label>

          <label class="block">
            <span class="font-semibold">Alasan refund</span>
            <input v-model="reason" data-testid="refund-reason" maxlength="255" placeholder="Alasan refund" class="mt-1 w-full rounded-xl border border-custom-border bg-surface px-3 py-2" />
          </label>

          <section class="space-y-2 rounded-xl border border-custom-border p-3" data-testid="refund-allocations">
            <div class="flex items-center justify-between">
              <h3 class="font-bold">Alokasi per Metode Pembayaran</h3>
              <button type="button" data-testid="refund-auto-cash-first" class="text-[10px] font-bold text-primary" @click="allocateCashFirst">
                Alokasi Otomatis — Tunai Dulu
              </button>
            </div>
            <div v-for="entry in allocationEntries" :key="entry.payment.id" class="flex items-center gap-2">
              <div class="min-w-0 flex-1">
                <p class="font-semibold uppercase">{{ entry.payment.payment_method }}</p>
                <p class="text-[10px] text-text-secondary">Maks. {{ formatRupiah(toMinorUnits(entry.max)) }}</p>
              </div>
              <input
                v-model="allocations[entry.payment.id]"
                :data-testid="`refund-allocation-${entry.payment.id}`"
                inputmode="decimal"
                class="w-32 rounded-lg border border-custom-border bg-surface px-2 py-1 text-right tabular-nums"
              />
            </div>
            <p class="text-[10px]" :class="allocationError ? 'text-error' : 'text-text-secondary'">
              Terpakai {{ formatRupiah(allocatedMinor) }} · Sisa alokasi {{ formatRupiah(remainingToAllocateMinor) }}
            </p>
            <p v-if="allocationError" class="text-[10px] font-semibold text-error">{{ allocationError }}</p>
          </section>

          <section class="space-y-2 rounded-xl border border-custom-border p-3">
            <h3 class="font-bold">Item Direfund</h3>
            <p v-if="offlineDeferred" data-testid="refund-restock-offline-warning" class="rounded-lg bg-warning/10 p-2 text-[10px] font-semibold text-warning">
              Order offline ini belum memotong stok (deferred); restock tidak dapat diaktifkan.
            </p>
            <div v-for="item in order.items" :key="item.id" class="space-y-1 rounded-lg border border-custom-border/60 p-2">
              <label class="flex items-center justify-between gap-2">
                <span class="font-semibold">{{ item.product_name }} · {{ item.variant_name }} × {{ item.quantity }}</span>
                <span class="tabular-nums">{{ formatRupiah(toMinorUnits(itemAmounts[item.id] ?? '0')) }}</span>
              </label>
              <label class="flex items-center gap-2">
                <input v-model="selectedItems[item.id]" type="checkbox" :data-testid="`refund-item-${item.id}`" />
                <span>Sertakan item dalam refund</span>
              </label>
              <label v-if="canRestock" class="flex items-center gap-2" :class="restockAllowedFor(item.id) ? '' : 'opacity-50'">
                <input
                  v-model="restockItems[item.id]"
                  type="checkbox"
                  :disabled="!restockAllowedFor(item.id)"
                  :data-testid="`refund-restock-${item.id}`"
                />
                <span>Kembalikan ke stok (Restock)</span>
              </label>
              <p v-if="canRestock && !item.allow_restock_on_refund" class="text-[10px] text-text-secondary">
                Produk ini tidak mengizinkan restock saat refund.
              </p>
            </div>
          </section>
        </div>

        <div class="mt-5 flex gap-2">
          <button type="button" class="flex-1 rounded-xl border border-custom-border px-4 py-2 text-xs font-semibold" :disabled="isSubmitting" @click="emit('close')">
            Batal
          </button>
          <button
            type="button"
            data-testid="refund-submit"
            class="flex-1 rounded-xl bg-primary px-4 py-2 text-xs font-bold text-surface disabled:opacity-40"
            :disabled="!canSubmit"
            @click="submit"
          >
            {{ isSubmitting ? 'Memproses...' : 'Proses Refund' }}
          </button>
        </div>
      </div>
    </div>
  </Teleport>
</template>
