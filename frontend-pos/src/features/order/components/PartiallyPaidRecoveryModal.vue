<script setup lang="ts">
import { reactive, ref, watch } from 'vue';
import { useOrderStore } from '@/features/order/stores/orderStore';
import { paymentIntentApi } from '@/features/payment/api/paymentIntentApi';
import QrCodeSvg from '@/features/payment/components/QrCodeSvg.vue';
import AlertBanner from '@/shared/components/common/AlertBanner.vue';
import { newIdempotencyKey } from '@shared/utils/idempotencyKey';
import { formatRupiah, fromMinorUnits, toMinorUnits } from '@shared/utils/money';
import { useModalFocus } from '@shared/composables/useModalFocus';
import type { PosOrder } from '@shared/types/order';

const props = defineProps<{
  isOpen: boolean;
}>();

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'completed', order: PosOrder): void;
  (e: 'open-drawer'): void;
}>();

interface RecoveryForm {
  method: 'cash' | 'edc_debit' | 'edc_credit';
  amount: string;
  cashReceived: string;
  reference: string;
  reason: string;
  voidReference: string;
}

const orderStore = useOrderStore();
const panel = ref<HTMLElement | null>(null);
const actionOrderId = ref<number | null>(null);
const localError = ref<string | null>(null);
const forms = reactive<Record<number, RecoveryForm>>({});

useModalFocus(panel, () => props.isOpen, {
  canClose: () => actionOrderId.value === null,
  onClose: () => emit('close'),
});

const ensureForm = (order: PosOrder): RecoveryForm => {
  if (!forms[order.id]) {
    const remaining = order.remaining_amount ?? '0.00';
    forms[order.id] = {
      method: 'cash',
      amount: remaining,
      cashReceived: remaining,
      reference: '',
      reason: '',
      voidReference: '',
    };
  }
  return forms[order.id]!;
};

const reload = async (): Promise<void> => {
  await orderStore.loadPartiallyPaid();
  for (const order of orderStore.partiallyPaidOrders) ensureForm(order);
};

watch(
  () => props.isOpen,
  (isOpen) => {
    if (isOpen) {
      localError.value = null;
      void reload();
    }
  },
  { immediate: true },
);

watch(
  () => orderStore.partiallyPaidOrders,
  (orders) => orders.forEach(ensureForm),
  { immediate: true },
);

const hasEdcLeg = (order: PosOrder): boolean =>
  order.payments.some(
    (payment) =>
      payment.status !== 'voided'
      && (payment.payment_method === 'edc_debit' || payment.payment_method === 'edc_credit'),
  );

const activeIntent = (order: PosOrder) => {
  const intent = order.active_payment_intent ?? null;
  return intent && intent.status === 'pending' ? intent : null;
};

const finishIfCompleted = (order: PosOrder): boolean => {
  if (order.status !== 'partially_paid') {
    emit('completed', order);
    return true;
  }
  return false;
};

const normalizeMoney = (value: string, fallback: string): string => {
  try {
    return fromMinorUnits(toMinorUnits(value.trim() || fallback));
  } catch {
    return fallback;
  }
};

const payRemaining = async (order: PosOrder): Promise<void> => {
  const form = ensureForm(order);
  localError.value = null;
  const fallback = order.remaining_amount || '0.00';
  const amount = normalizeMoney(form.amount, fallback);
  const payload = form.method === 'cash'
    ? {
        payment_method: 'cash' as const,
        amount,
        cash_received: normalizeMoney(form.cashReceived, amount),
      }
    : {
        payment_method: form.method,
        amount,
        reference_number: form.reference.trim() || undefined,
      };

  actionOrderId.value = order.id;
  const result = await orderStore.addPayment(order.id, payload, newIdempotencyKey());
  actionOrderId.value = null;

  if (result === null) {
    localError.value = orderStore.error?.message ?? 'Gagal mencatat pembayaran.';
    return;
  }

  if (result.openDrawer) emit('open-drawer');
  if (!finishIfCompleted(result.order)) await reload();
};

const retryQris = async (order: PosOrder): Promise<void> => {
  localError.value = null;
  actionOrderId.value = order.id;
  const result = await orderStore.addPayment(
    order.id,
    { payment_method: 'qris_dynamic', amount: order.remaining_amount ?? '0.00' },
    newIdempotencyKey(),
  );
  actionOrderId.value = null;

  if (result === null) {
    localError.value = orderStore.error?.message ?? 'Gagal membuat QRIS.';
    return;
  }

  if (!finishIfCompleted(result.order)) await reload();
};

const refreshQris = async (order: PosOrder): Promise<void> => {
  const intent = activeIntent(order);
  if (!intent) return;
  localError.value = null;
  actionOrderId.value = order.id;

  try {
    const updated = (await paymentIntentApi.refresh(intent.uuid)).data.data;
    if (updated.status === 'settled') {
      const fresh = await orderStore.loadOrder(order.id);
      actionOrderId.value = null;
      if (fresh !== null && finishIfCompleted(fresh)) return;
    }
    await reload();
  } catch {
    localError.value = 'Gagal mengecek status QRIS.';
  } finally {
    actionOrderId.value = null;
  }
};

const cancelQris = async (order: PosOrder): Promise<void> => {
  const intent = activeIntent(order);
  if (!intent) return;
  localError.value = null;
  actionOrderId.value = order.id;

  try {
    await paymentIntentApi.cancel(intent.uuid);
    await reload();
  } catch {
    localError.value = 'Gagal membatalkan QRIS.';
  } finally {
    actionOrderId.value = null;
  }
};

const cancelSession = async (order: PosOrder): Promise<void> => {
  const form = ensureForm(order);
  localError.value = null;
  const reason = form.reason.trim();

  if (reason.length < 5) {
    localError.value = 'Alasan pembatalan sesi minimal 5 karakter.';
    return;
  }

  if (hasEdcLeg(order) && form.voidReference.trim() === '') {
    localError.value = 'Nomor referensi void EDC wajib diisi karena sesi memiliki leg EDC.';
    return;
  }

  actionOrderId.value = order.id;
  const cancelled = await orderStore.cancelPaymentSession(order.id, {
    reason,
    void_reference: form.voidReference.trim() || undefined,
  });
  actionOrderId.value = null;

  if (cancelled === null) {
    localError.value = orderStore.error?.message ?? 'Gagal membatalkan sesi pembayaran.';
    return;
  }

  await reload();
};
</script>

<template>
  <Teleport to="body">
    <div
      v-if="isOpen"
      class="fixed inset-0 z-[155] flex items-center justify-center bg-black/40 p-4 backdrop-blur-sm"
      @click.self="emit('close')"
    >
      <div
        ref="panel"
        role="dialog"
        aria-modal="true"
        aria-labelledby="partial-recovery-title"
        tabindex="-1"
        data-testid="partially-paid-modal"
        class="flex max-h-[90vh] w-full max-w-2xl flex-col rounded-2xl bg-surface shadow-2xl outline-none"
      >
        <header class="flex items-center justify-between border-b border-custom-border/50 p-5">
          <div>
            <h2 id="partial-recovery-title" class="text-sm font-bold">Sesi Pembayaran Tertunda</h2>
            <p class="mt-0.5 text-[11px] text-text-secondary">
              Selesaikan sisa tagihan dengan QRIS, Tunai, atau EDC — atau batalkan sesi.
            </p>
          </div>
          <button
            type="button"
            class="rounded-xl border border-custom-border px-3 py-1.5 text-[11px] font-semibold hover:bg-white/60 disabled:opacity-40"
            :disabled="actionOrderId !== null"
            @click="emit('close')"
          >
            Tutup
          </button>
        </header>

        <div class="flex-1 space-y-4 overflow-y-auto p-5">
          <AlertBanner v-if="localError" :message="localError" type="error" />
          <AlertBanner v-if="orderStore.error" :message="orderStore.error.message" type="error" />

          <p v-if="orderStore.isPartialLoading && orderStore.partiallyPaidOrders.length === 0" class="py-8 text-center text-xs text-text-secondary">
            Memuat sesi pembayaran...
          </p>
          <p v-else-if="orderStore.partiallyPaidOrders.length === 0" class="py-8 text-center text-xs text-text-secondary">
            Tidak ada sesi pembayaran tertunda.
          </p>

          <article
            v-for="order in orderStore.partiallyPaidOrders"
            :key="order.id"
            :data-testid="`partial-order-${order.id}`"
            class="space-y-3 rounded-2xl border border-warning/30 bg-warning/5 p-4 text-xs"
          >
            <div class="flex flex-wrap items-start justify-between gap-2">
              <div>
                <p class="text-sm font-bold">{{ order.order_number }}</p>
                <p class="mt-0.5 text-[11px] text-text-secondary">
                  Dibayar {{ formatRupiah(toMinorUnits(order.paid_amount ?? '0')) }} ·
                  Sisa <strong class="text-warning">{{ formatRupiah(toMinorUnits(order.remaining_amount ?? '0')) }}</strong>
                </p>
              </div>
              <span class="rounded-full bg-warning/15 px-2 py-0.5 text-[10px] font-bold uppercase text-warning">
                {{ order.status }}
              </span>
            </div>

            <div class="space-y-1 rounded-xl bg-surface/70 p-3 text-[11px]">
              <div v-for="payment in order.payments" :key="payment.id" class="flex justify-between gap-2">
                <span class="font-semibold uppercase">
                  {{ payment.payment_method }}
                  <span v-if="payment.status === 'voided'" class="text-error">(void)</span>
                </span>
                <span class="tabular-nums">{{ formatRupiah(toMinorUnits(payment.applied_amount ?? payment.amount)) }}</span>
              </div>
            </div>

            <div v-if="activeIntent(order)" data-testid="partial-active-intent" class="space-y-2 rounded-xl border border-primary/20 bg-surface p-3">
              <div class="flex items-center justify-between">
                <span class="font-bold text-primary">QRIS menunggu pembayaran</span>
                <span class="rounded-full bg-primary/10 px-2 py-0.5 text-[10px] font-bold text-primary">
                  {{ formatRupiah(toMinorUnits(activeIntent(order)!.amount)) }}
                </span>
              </div>
              <div class="flex justify-center">
                <QrCodeSvg v-if="activeIntent(order)!.qr_string" :value="activeIntent(order)!.qr_string!" />
              </div>
              <div class="flex gap-2">
                <button
                  type="button"
                  data-testid="partial-qris-refresh"
                  class="flex-1 rounded-xl border border-custom-border px-3 py-2 text-[11px] font-semibold disabled:opacity-40"
                  :disabled="actionOrderId === order.id"
                  @click="refreshQris(order)"
                >
                  Cek Status QRIS
                </button>
                <button
                  type="button"
                  data-testid="partial-qris-cancel"
                  class="flex-1 rounded-xl border border-error/30 px-3 py-2 text-[11px] font-semibold text-error disabled:opacity-40"
                  :disabled="actionOrderId === order.id"
                  @click="cancelQris(order)"
                >
                  Batalkan QR
                </button>
              </div>
            </div>

            <button
              v-else
              type="button"
              data-testid="partial-retry-qris"
              class="w-full rounded-xl border border-primary bg-primary/10 px-3 py-2 text-[11px] font-bold text-primary disabled:opacity-40"
              :disabled="actionOrderId === order.id"
              @click="retryQris(order)"
            >
              Buat Ulang QRIS Sisa {{ formatRupiah(toMinorUnits(order.remaining_amount ?? '0')) }}
            </button>

            <div class="grid gap-2 rounded-xl border border-custom-border bg-surface p-3 md:grid-cols-2">
              <label class="block text-[11px]">
                <span class="font-semibold">Metode pelunasan sisa</span>
                <select v-model="ensureForm(order).method" data-testid="partial-pay-method" class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-2 py-1">
                  <option value="cash">Tunai</option>
                  <option value="edc_debit">EDC Debit</option>
                  <option value="edc_credit">EDC Credit</option>
                </select>
              </label>
              <label class="block text-[11px]">
                <span class="font-semibold">Nominal diterapkan</span>
                <input v-model="ensureForm(order).amount" data-testid="partial-pay-amount" inputmode="decimal" class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-2 py-1 tabular-nums" />
              </label>
              <label v-if="ensureForm(order).method === 'cash'" class="block text-[11px]">
                <span class="font-semibold">Uang diterima</span>
                <input v-model="ensureForm(order).cashReceived" data-testid="partial-pay-cash-received" inputmode="decimal" class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-2 py-1 tabular-nums" />
              </label>
              <label v-else class="block text-[11px]">
                <span class="font-semibold">Referensi EDC</span>
                <input v-model="ensureForm(order).reference" data-testid="partial-pay-reference" maxlength="64" class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-2 py-1" />
              </label>
              <button
                type="button"
                data-testid="partial-pay-submit"
                class="rounded-xl bg-primary px-3 py-2 text-[11px] font-bold text-surface disabled:opacity-40 md:col-span-2"
                :disabled="actionOrderId === order.id"
                @click="payRemaining(order)"
              >
                {{ actionOrderId === order.id ? 'Memproses...' : 'Bayar Sisa Tagihan' }}
              </button>
            </div>

            <div class="space-y-2 rounded-xl border border-error/20 bg-error/5 p-3">
              <p class="text-[11px] font-bold text-error">Batalkan Sesi Pembayaran</p>
              <p v-if="hasEdcLeg(order)" data-testid="partial-edc-warning" class="text-[10px] font-semibold text-warning">
                Sesi memiliki leg EDC. Pastikan void sudah dilakukan di mesin EDC fisik dan isi nomor referensi void.
              </p>
              <div class="grid gap-2 md:grid-cols-2">
                <input v-model="ensureForm(order).reason" data-testid="partial-cancel-reason" maxlength="255" placeholder="Alasan pembatalan (wajib)" class="rounded-lg border border-custom-border bg-surface px-2 py-1 text-[11px]" />
                <input v-if="hasEdcLeg(order)" v-model="ensureForm(order).voidReference" data-testid="partial-void-reference" maxlength="100" placeholder="Referensi void EDC" class="rounded-lg border border-custom-border bg-surface px-2 py-1 text-[11px]" />
              </div>
              <button
                type="button"
                data-testid="partial-cancel-session"
                class="w-full rounded-xl border border-error/30 px-3 py-2 text-[11px] font-bold text-error disabled:opacity-40"
                :disabled="actionOrderId === order.id"
                @click="cancelSession(order)"
              >
                Batalkan Sesi
              </button>
            </div>
          </article>
        </div>
      </div>
    </div>
  </Teleport>
</template>
