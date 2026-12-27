<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useNow } from '@vueuse/core';
import { usePaymentIntentStore } from '@/features/payment/stores/paymentIntentStore';
import { useOrderStore } from '@/features/order/stores/orderStore';
import QrCodeSvg from '@/features/payment/components/QrCodeSvg.vue';
import AlertBanner from '@/shared/components/common/AlertBanner.vue';
import { newIdempotencyKey } from '@shared/utils/idempotencyKey';
import { formatRupiah, toMinorUnits } from '@shared/utils/money';
import type {
  CreatePaymentIntentPayload,
  PaymentIntentStatus,
} from '@shared/types/payment';
import type { OrderErrorCode, OrderQuote, PosOrder } from '@shared/types/order';

const props = defineProps<{
  quote: OrderQuote;
  mode: 'checkout' | 'settle-open-bill';
  openBillId?: number | null;
  billVersion?: number | null;
  resumeIntentUuid?: string | null;
}>();

const emit = defineEmits<{
  (e: 'paid', order: PosOrder): void;
  (e: 'error-code', code: OrderErrorCode | string): void;
  (e: 'catalog-changed'): void;
}>();

const paymentStore = usePaymentIntentStore();
const orderStore = useOrderStore();
const now = useNow({ interval: 1000 });

const idempotencyKey = ref(newIdempotencyKey());
const paidForIntent = ref<string | null>(null);
let pollTimer: ReturnType<typeof setInterval> | null = null;

const intent = computed(() => paymentStore.intent);

const statusLabels: Record<PaymentIntentStatus, string> = {
  pending: 'Menunggu pembayaran',
  pending_review: 'Pembayaran ditinjau',
  captured: 'Pembayaran diterima',
  settled: 'Lunas',
  captured_unsettled: 'Perlu tindak lanjut',
  failed: 'Gagal',
  expired: 'Kedaluwarsa',
  cancelled: 'Dibatalkan',
};

const statusLabel = computed(() =>
  intent.value ? statusLabels[intent.value.status] : '',
);

const effectiveExpiryMs = computed<number | null>(() => {
  const current = intent.value;
  if (current === null) return null;

  const values = [current.expires_at, current.provider_expires_at]
    .filter((value): value is string => typeof value === 'string' && value !== '')
    .map((value) => new Date(value).getTime())
    .filter((value) => Number.isFinite(value));

  return values.length === 0 ? null : Math.min(...values);
});

const remainingSeconds = computed(() => {
  if (effectiveExpiryMs.value === null) return 0;

  return Math.max(0, Math.floor((effectiveExpiryMs.value - now.value.getTime()) / 1000));
});

const formatCountdown = (seconds: number): string => {
  const safe = Math.max(0, seconds);
  const minutes = Math.floor(safe / 60);
  const rest = safe % 60;

  return `${String(minutes).padStart(2, '0')}:${String(rest).padStart(2, '0')}`;
};

const unsettledReasonLabel = computed(() => {
  const reason = intent.value?.unsettled_reason;
  if (!reason) return 'Pembayaran perlu ditinjau manual.';

  return {
    amount_mismatch: 'Nominal yang diterima berbeda dengan tagihan.',
    late_capture_after_terminal: 'Pembayaran masuk setelah QRIS kedaluwarsa/dibatalkan.',
    product_inactive: 'Produk atau varian sudah tidak aktif saat settlement.',
    insufficient_stock: 'Stok bahan tidak mencukupi saat settlement.',
    open_bill_not_open: 'Tagihan sudah tidak terbuka saat settlement.',
    open_bill_version_mismatch: 'Tagihan berubah setelah QR dibuat.',
    open_bill_fingerprint_mismatch: 'Isi tagihan berubah setelah QR dibuat.',
    grace_period_exhausted: 'Shift sudah memakai transaksi grace period.',
  }[reason] ?? reason;
});

const reportErrorCode = (): void => {
  const code = paymentStore.error?.code;
  if (!code) return;

  if (code === 'no_open_shift' || code === 'shift_not_open' || code === 'grace_period_exhausted') {
    emit('error-code', code);
  } else if (code === 'catalog_changed') {
    emit('catalog-changed');
  }
};

const stopPolling = (): void => {
  if (pollTimer !== null) {
    clearInterval(pollTimer);
    pollTimer = null;
  }
};

const shouldPoll = (status: PaymentIntentStatus | undefined): boolean =>
  status === 'pending' || status === 'captured';

const startPolling = (): void => {
  stopPolling();

  if (!shouldPoll(intent.value?.status)) return;

  pollTimer = setInterval(() => {
    const uuid = paymentStore.intent?.uuid;
    if (uuid && shouldPoll(paymentStore.intent?.status)) {
      void paymentStore.loadIntent(uuid).then(() => reportErrorCode());
    }
  }, 3000);
};

const emitPaidOnce = async (): Promise<void> => {
  const current = intent.value;
  if (
    current === null
    || current.status !== 'settled'
    || current.settled_order_id === null
    || paidForIntent.value === current.uuid
  ) {
    return;
  }

  paidForIntent.value = current.uuid;
  const order = await orderStore.loadOrder(current.settled_order_id);

  if (order !== null) {
    paymentStore.reset();
    emit('paid', order);
  } else {
    reportErrorCode();
  }
};

const buildPayload = (): CreatePaymentIntentPayload => {
  if (props.mode === 'settle-open-bill') {
    return {
      source_type: 'open_bill',
      open_bill_id: props.openBillId ?? props.quote.channel.id,
      expected_bill_version: props.billVersion ?? 0,
    };
  }

  return {
    source_type: 'direct_checkout',
    sales_channel_id: props.quote.channel.id,
    expected_grand_total: props.quote.grand_total,
    items: props.quote.items.map((item) => ({
      variant_id: item.variant_id,
      quantity: item.quantity,
      selected_option_ids: item.modifiers
        .map((modifier) => modifier.modifier_option_id)
        .filter((id) => id > 0),
    })),
  };
};

const create = async (): Promise<void> => {
  const created = await paymentStore.createIntent(buildPayload(), idempotencyKey.value);
  reportErrorCode();

  if (created !== null) {
    startPolling();
  }
};

const checkNow = async (): Promise<void> => {
  const uuid = intent.value?.uuid;
  if (!uuid) return;

  await paymentStore.refreshIntent(uuid);
  reportErrorCode();
};

const cancel = async (): Promise<void> => {
  const uuid = intent.value?.uuid;
  if (!uuid) return;

  await paymentStore.cancelIntent(uuid);
  reportErrorCode();
};

const newAttempt = (): void => {
  stopPolling();
  idempotencyKey.value = newIdempotencyKey();
  paidForIntent.value = null;
  paymentStore.reset();
};

watch(
  () => `${intent.value?.uuid ?? ''}|${intent.value?.status ?? ''}`,
  () => {
    if (shouldPoll(intent.value?.status)) {
      startPolling();
    } else {
      stopPolling();
    }

    if (intent.value?.status === 'settled') {
      void emitPaidOnce();
    }
  },
  { immediate: true },
);

onMounted(async () => {
  if (props.resumeIntentUuid) {
    if (paymentStore.intent?.uuid !== props.resumeIntentUuid) {
      await paymentStore.loadIntent(props.resumeIntentUuid);
    }
    reportErrorCode();
    return;
  }

  const existing = paymentStore.intent;
  if (existing === null) return;

  const belongsToOpenBill =
    props.mode === 'settle-open-bill'
    && props.openBillId !== null
    && props.openBillId !== undefined
    && existing.open_bill_id === props.openBillId;
  const isDirect = props.mode === 'checkout' && existing.source_type === 'direct_checkout';
  const keep = (belongsToOpenBill || isDirect) && shouldPoll(existing.status);

  if (!keep) {
    paymentStore.reset();
    idempotencyKey.value = newIdempotencyKey();
  }
});

onBeforeUnmount(() => {
  stopPolling();
});
</script>

<template>
  <section
    data-testid="qris-dynamic-panel"
    class="space-y-3 rounded-xl border border-custom-border p-4 text-xs"
  >
    <AlertBanner v-if="paymentStore.error" :message="paymentStore.error.message" type="error" />

    <template v-if="intent === null">
      <p class="text-[11px] text-text-secondary">
        QRIS dinamis gateway untuk seluruh total tagihan. Buat QR lalu minta pelanggan memindai.
      </p>
      <button
        type="button"
        data-testid="create-dynamic-qris"
        class="w-full rounded-xl bg-primary px-4 py-3 text-xs font-bold text-surface disabled:opacity-40"
        :disabled="paymentStore.isSubmitting"
        @click="create"
      >
        {{ paymentStore.isSubmitting ? 'Membuat QR...' : 'Buat QRIS Dinamis' }}
      </button>
    </template>

    <template v-else>
      <div class="flex items-center justify-between gap-2">
        <span class="text-text-secondary">Status QRIS</span>
        <span
          data-testid="qris-status"
          :data-status="intent.status"
          class="rounded-full bg-background px-2 py-0.5 font-bold text-text-primary"
        >
          {{ statusLabel }}
        </span>
      </div>

      <div class="flex justify-between">
        <span class="text-text-secondary">Nominal</span>
        <span class="font-bold tabular-nums">{{ formatRupiah(toMinorUnits(quote.grand_total)) }}</span>
      </div>

      <template v-if="intent.status === 'pending'">
        <div class="flex justify-center">
          <QrCodeSvg v-if="intent.qr_string" :value="intent.qr_string" />
          <p v-else class="py-10 text-center text-[11px] text-text-secondary">
            Menunggu QR dari gateway...
          </p>
        </div>
        <div class="flex justify-between">
          <span class="text-text-secondary">Kedaluwarsa dalam</span>
          <span data-testid="qris-countdown" class="font-bold tabular-nums">
            {{ formatCountdown(remainingSeconds) }}
          </span>
        </div>
        <p class="text-[10px] text-text-secondary">
          Scan QR dengan aplikasi pembayaran. Status diperiksa otomatis setiap 3 detik.
        </p>
        <div class="flex gap-2">
          <button
            type="button"
            data-testid="qris-check-now"
            class="flex-1 rounded-xl border border-custom-border px-3 py-2 text-[11px] font-semibold disabled:opacity-40"
            :disabled="paymentStore.isChecking"
            @click="checkNow"
          >
            Cek Status Sekarang
          </button>
          <button
            type="button"
            data-testid="qris-cancel"
            class="flex-1 rounded-xl border border-error/30 px-3 py-2 text-[11px] font-semibold text-error disabled:opacity-40"
            :disabled="paymentStore.isChecking"
            @click="cancel"
          >
            Batalkan QR
          </button>
        </div>
      </template>

      <p v-else-if="intent.status === 'captured'" data-testid="qris-captured" class="rounded-xl bg-primary/5 p-3 text-[11px] font-semibold text-primary">
        Pembayaran diterima. Sedang menyelesaikan pesanan...
      </p>

      <p v-else-if="intent.status === 'settled'" data-testid="qris-settled" class="rounded-xl bg-success/10 p-3 text-[11px] font-semibold text-success">
        Pembayaran berhasil. Memuat struk...
      </p>

      <div v-else-if="intent.status === 'captured_unsettled'" data-testid="qris-unsettled" class="space-y-1 rounded-xl border border-warning/30 bg-warning/5 p-3 text-[11px] text-warning">
        <p class="font-bold">Uang diterima — perlu tindak lanjut Back Office, jangan minta bayar ulang.</p>
        <p>{{ unsettledReasonLabel }}</p>
        <p v-if="intent.captured_amount">Nominal tertangkap: {{ formatRupiah(toMinorUnits(intent.captured_amount)) }}</p>
      </div>

      <template v-else-if="intent.status === 'failed'">
        <p data-testid="qris-failed" class="rounded-xl bg-error/5 p-3 text-[11px] font-semibold text-error">
          Pembayaran gagal{{ intent.failure_reason ? `: ${intent.failure_reason}` : '.' }}
        </p>
        <button type="button" data-testid="qris-new-attempt" class="w-full rounded-xl border border-custom-border px-3 py-2 text-[11px] font-semibold" @click="newAttempt">
          Buat QRIS Baru
        </button>
      </template>

      <template v-else-if="intent.status === 'expired'">
        <p data-testid="qris-expired" class="rounded-xl bg-warning/5 p-3 text-[11px] font-semibold text-warning">
          QRIS kedaluwarsa.
        </p>
        <button type="button" data-testid="qris-new-attempt" class="w-full rounded-xl border border-custom-border px-3 py-2 text-[11px] font-semibold" @click="newAttempt">
          Buat QRIS Baru
        </button>
      </template>

      <template v-else-if="intent.status === 'cancelled'">
        <p data-testid="qris-cancelled" class="rounded-xl bg-background p-3 text-[11px] font-semibold text-text-secondary">
          QRIS dibatalkan.
        </p>
        <button type="button" data-testid="qris-new-attempt" class="w-full rounded-xl border border-custom-border px-3 py-2 text-[11px] font-semibold" @click="newAttempt">
          Buat QRIS Baru
        </button>
      </template>
    </template>
  </section>
</template>
