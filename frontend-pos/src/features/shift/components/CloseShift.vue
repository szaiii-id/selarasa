<script setup lang="ts">
import { computed, reactive, ref } from 'vue';
import { useShiftStore } from '@/features/shift/stores/shiftStore';
import { paymentIntentApi } from '@/features/payment/api/paymentIntentApi';
import { usePrintService } from '@/features/printing/services/printService';
import type { CloseShiftPayload } from '@/features/shift/types/shift';
import type { PendingShiftPaymentIntent } from '@shared/types/payment';
import ShiftPin from '@/features/shift/components/ShiftPin.vue';
import AlertBanner from '@/shared/components/common/AlertBanner.vue';
import DenominationCounter from '@/features/shift/components/DenominationCounter.vue';
import { useCurrencyInput } from '@/features/shift/composables/useCurrencyInput';
import { formatRupiah, moneyStringFromInput, toMinorUnits } from '@shared/utils/money';
import { newIdempotencyKey } from '@shared/utils/idempotencyKey';

defineProps<{
  isOpen: boolean;
}>();

const emit = defineEmits(['close', 'success']);
const shiftStore = useShiftStore();

const currentStep = ref<1 | 2 | 3>(1);
const closeIdempotencyKey = ref(newIdempotencyKey());

const counted = ref(0);
const countedTouched = ref(false);
const closingNote = ref('');
const showDenominations = ref(false);
const denominationBreakdown = ref<Record<string, number> | null>(null);
const counter = ref<InstanceType<typeof DenominationCounter> | null>(null);

// PIN stays in a payload-shaped object because ShiftPin mutates it.
const pinForm = reactive<CloseShiftPayload>({
  expected_version: 0,
  closing_balance: '0.00',
  pin_code: '',
  denomination_breakdown: null,
  closing_note: null,
  idempotency_key: closeIdempotencyKey.value,
});

const formattedClosingBalance = useCurrencyInput(
  () => counted.value,
  (val) => {
    counted.value = val;
    countedTouched.value = true;
  },
);

const zReport = computed(() => shiftStore.lastZReport);

const varianceNoteInput = ref('');
const noteSubmitted = ref(false);
const pendingActionUuid = ref<string | null>(null);
const pendingActionMessage = ref<string | null>(null);

const pendingIntents = computed<PendingShiftPaymentIntent[]>(
  () => shiftStore.pendingPaymentIntents ?? [],
);
const showPendingIntents = computed(
  () => pendingIntents.value.length > 0 || shiftStore.errorCode === 'pending_payment_intents',
);
const partiallyPaidOrders = computed(() => shiftStore.partiallyPaidOrders ?? []);
const showPartiallyPaid = computed(
  () => partiallyPaidOrders.value.length > 0 || shiftStore.errorCode === 'shift_has_partially_paid_orders',
);

const errorMessageOf = (caught: unknown, fallback: string): string => {
  const response = (caught as { response?: { data?: { message?: string } } }).response;
  return response?.data?.message ?? fallback;
};

const replacePendingIntent = (updated: PendingShiftPaymentIntent): void => {
  const list = [...pendingIntents.value];
  const index = list.findIndex((item) => item.uuid === updated.uuid);

  if (updated.status !== 'pending') {
    if (index >= 0) list.splice(index, 1);
  } else if (index >= 0) {
    list[index] = updated;
  } else {
    list.push(updated);
  }

  shiftStore.pendingPaymentIntents = list;
};

const checkPendingIntent = async (intent: PendingShiftPaymentIntent): Promise<void> => {
  pendingActionUuid.value = intent.uuid;
  pendingActionMessage.value = null;

  try {
    const updated = (await paymentIntentApi.refresh(intent.uuid)).data.data;
    replacePendingIntent({
      uuid: updated.uuid,
      status: updated.status,
      amount: updated.amount,
      captured_amount: updated.captured_amount,
      merchant_order_id: updated.merchant_order_id,
      expires_at: updated.expires_at ?? intent.expires_at,
    });
    pendingActionMessage.value = updated.status === 'pending'
      ? 'Pembayaran masih pending. Coba cek lagi nanti atau batalkan QR.'
      : `Status QRIS terbaru: ${updated.status}.`;
  } catch (caught: unknown) {
    pendingActionMessage.value = errorMessageOf(caught, 'Gagal mengecek status QRIS.');
  } finally {
    pendingActionUuid.value = null;
  }
};

const cancelPendingIntent = async (intent: PendingShiftPaymentIntent): Promise<void> => {
  pendingActionUuid.value = intent.uuid;
  pendingActionMessage.value = null;

  try {
    const updated = (await paymentIntentApi.cancel(intent.uuid)).data.data;
    replacePendingIntent({
      uuid: updated.uuid,
      status: updated.status,
      amount: updated.amount,
      captured_amount: updated.captured_amount,
      merchant_order_id: updated.merchant_order_id,
      expires_at: updated.expires_at ?? intent.expires_at,
    });
    pendingActionMessage.value = updated.status === 'cancelled'
      ? 'QRIS dibatalkan. Anda dapat menutup shift kembali.'
      : `Status QRIS terbaru: ${updated.status}.`;
  } catch (caught: unknown) {
    pendingActionMessage.value = errorMessageOf(caught, 'Gagal membatalkan QRIS.');
  } finally {
    pendingActionUuid.value = null;
  }
};

const reset = (): void => {
  shiftStore.clearErrors();
  closeIdempotencyKey.value = newIdempotencyKey();
  pinForm.idempotency_key = closeIdempotencyKey.value;
  currentStep.value = 1;
  counted.value = 0;
  countedTouched.value = false;
  closingNote.value = '';
  showDenominations.value = false;
  denominationBreakdown.value = null;
  pinForm.pin_code = '';
  varianceNoteInput.value = '';
  noteSubmitted.value = false;
  pendingActionUuid.value = null;
  pendingActionMessage.value = null;
};

const closeModal = (): void => {
  reset();
  emit('close');
};

const applyDenominationTotal = (): void => {
  if (!counter.value) return;

  counted.value = Number(counter.value.total);
  denominationBreakdown.value = counter.value.breakdown as Record<string, number>;
  countedTouched.value = true;
};

const goToStep2 = (): void => {
  shiftStore.clearErrors();

  if (!countedTouched.value) {
    shiftStore.errorMessage = 'Please enter the total cash in drawer.';
    return;
  }

  pinForm.closing_balance = moneyStringFromInput(counted.value);
  pinForm.denomination_breakdown = denominationBreakdown.value as Record<number, number> | null;
  pinForm.closing_note = closingNote.value.trim() || null;
  pinForm.expected_version = shiftStore.currentShift?.version ?? 0;
  pinForm.pin_code = '';
  pinForm.idempotency_key = closeIdempotencyKey.value;
  currentStep.value = 2;
};

const handleCloseShift = async (): Promise<void> => {
  if (pinForm.pin_code.length !== 6) {
    shiftStore.errorMessage = 'PIN must be 6 digits.';
    return;
  }

  const success = await shiftStore.closeShift({ ...pinForm });

  if (success && shiftStore.lastZReport) {
    currentStep.value = 3;
    usePrintService().printDocument({
      document_type: 'shift_report',
      shift_id: shiftStore.lastZReport.shift_id,
    }).catch(() => undefined);
    return;
  }

  if (!success) pinForm.pin_code = '';
};

const submitNote = async (): Promise<void> => {
  if (!zReport.value) return;

  if (await shiftStore.submitClosingNote(zReport.value.shift_id, varianceNoteInput.value)) {
    noteSubmitted.value = true;
  }
};

const print = (): void => window.print();

const finish = (): void => {
  closeModal();
  emit('success');
};
</script>

<template>
  <Teleport to="body">
    <div v-if="isOpen" class="fixed inset-0 z-[100] flex flex-col items-center justify-center bg-background px-6 py-10 min-h-screen w-full overflow-y-auto">

      <div class="absolute top-6 right-6 z-10 animate-fade-in">
        <button
          type="button"
          class="flex items-center gap-2 rounded-xl border border-custom-border bg-surface px-4 py-2.5 text-sm font-semibold text-text-secondary shadow-sm transition-colors hover:border-error/30 hover:bg-error/10 hover:text-error"
          @click="closeModal"
        >
          <span>Cancel</span>
        </button>
      </div>

      <div class="mb-10 flex flex-col items-center text-center">
        <h1 class="text-3xl font-extrabold tracking-tight">End Shift</h1>
        <p class="mt-2 text-lg text-text-secondary">
          <template v-if="currentStep === 1">Count your cash drawer to end shift</template>
          <template v-else-if="currentStep === 2">Verify your shift details</template>
          <template v-else>Z-Report</template>
        </p>
      </div>

      <div
        v-if="(shiftStore.currentShift?.open_bills_count ?? 0) > 0"
        class="mb-4 w-full max-w-2xl rounded-xl border border-warning/30 bg-warning/10 p-3 text-xs font-semibold text-warning"
      >
        Terdapat {{ shiftStore.currentShift?.open_bills_count }} tagihan terbuka yang otomatis diteruskan ke shift berikutnya.
      </div>

      <AlertBanner v-if="shiftStore.errorMessage" :message="shiftStore.errorMessage" type="error" />

      <div
        v-if="showPartiallyPaid"
        data-testid="partially-paid-orders"
        class="mb-4 w-full max-w-2xl space-y-2 rounded-2xl border border-warning/30 bg-warning/5 p-4 text-xs text-warning"
      >
        <h3 class="font-bold">Sesi pembayaran multi-tender belum selesai</h3>
        <p v-if="partiallyPaidOrders.length === 0">
          Masih ada order partially_paid pada shift ini. Selesaikan atau batalkan sesinya sebelum menutup shift.
        </p>
        <ul class="space-y-2">
          <li
            v-for="order in partiallyPaidOrders"
            :key="order.id"
            data-testid="partially-paid-order-row"
            class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-warning/20 bg-surface/80 p-2 text-text-primary"
          >
            <span class="font-semibold">{{ order.order_number }}</span>
            <span class="tabular-nums">
              Sisa {{ formatRupiah(toMinorUnits(order.remaining_amount)) }} / {{ formatRupiah(toMinorUnits(order.grand_total)) }}
            </span>
          </li>
        </ul>
        <p class="font-semibold">Tutup modal ini dan selesaikan sesi lewat tombol "Sesi Pembayaran Tertunda".</p>
      </div>

      <div
        v-if="showPendingIntents"
        data-testid="pending-payment-intents"
        class="mb-4 w-full max-w-2xl space-y-2 rounded-2xl border border-warning/30 bg-warning/5 p-4 text-xs text-warning"
      >
        <h3 class="font-bold">QRIS dinamis masih pending</h3>
        <p v-if="pendingIntents.length === 0">
          Masih ada pembayaran pending pada shift ini. Cek status atau batalkan QRIS terlebih dahulu.
        </p>
        <ul class="space-y-2">
          <li
            v-for="intent in pendingIntents"
            :key="intent.uuid"
            data-testid="pending-payment-intent"
            class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-warning/20 bg-surface/80 p-2 text-text-primary"
          >
            <span class="font-semibold tabular-nums">
              {{ intent.uuid.slice(0, 8) }} · {{ formatRupiah(toMinorUnits(intent.amount)) }} · {{ intent.status }}
            </span>
            <span class="flex gap-2">
              <button
                type="button"
                data-testid="pending-intent-check"
                class="rounded-lg border border-custom-border px-2 py-1 text-[10px] font-semibold disabled:opacity-40"
                :disabled="pendingActionUuid === intent.uuid"
                @click="checkPendingIntent(intent)"
              >
                Cek Status
              </button>
              <button
                type="button"
                data-testid="pending-intent-cancel"
                class="rounded-lg border border-error/30 px-2 py-1 text-[10px] font-semibold text-error disabled:opacity-40"
                :disabled="pendingActionUuid === intent.uuid"
                @click="cancelPendingIntent(intent)"
              >
                Batalkan QR
              </button>
            </span>
          </li>
        </ul>
        <p v-if="pendingActionMessage" data-testid="pending-intent-message" class="font-semibold">
          {{ pendingActionMessage }}
        </p>
      </div>

      <!-- Step 1: blind count -->
      <div v-if="currentStep === 1" class="w-full max-w-2xl space-y-6">
        <div>
          <label class="mb-3 block text-sm font-bold uppercase tracking-wider">Total Cash in Drawer</label>
          <div class="relative">
            <span class="absolute inset-y-0 left-0 flex items-center pl-6 text-xl font-bold text-text-secondary">Rp</span>
            <input
              v-model="formattedClosingBalance"
              type="text"
              inputmode="numeric"
              class="w-full rounded-3xl border-2 border-custom-border bg-surface py-5 pl-16 pr-6 text-2xl font-bold text-text-primary shadow-sm outline-none transition-colors focus-visible:border-primary focus-visible:ring-2 focus-visible:ring-primary/20"
              placeholder="0"
            />
          </div>
          <p v-if="shiftStore.validationErrors?.closing_balance" class="mt-2 text-xs font-medium text-error">
            {{ shiftStore.validationErrors.closing_balance[0] }}
          </p>
        </div>

        <div class="space-y-3">
          <button
            type="button"
            class="rounded-xl border border-custom-border px-4 py-2 text-xs font-semibold hover:bg-white/60"
            @click="showDenominations = !showDenominations"
          >
            {{ showDenominations ? 'Hide' : 'Open' }} denomination counter
          </button>

          <DenominationCounter v-if="showDenominations" ref="counter" />

          <button
            v-if="showDenominations"
            type="button"
            class="rounded-xl bg-primary/10 px-4 py-2 text-xs font-semibold text-primary"
            @click="applyDenominationTotal"
          >
            Use this total
          </button>
        </div>

        <div>
          <label class="mb-3 block text-sm font-bold uppercase tracking-wider">
            Notes <span class="font-medium lowercase text-text-secondary">(Optional)</span>
          </label>
          <textarea
            v-model="closingNote"
            rows="2"
            maxlength="255"
            class="w-full resize-none rounded-3xl border-2 border-custom-border bg-surface px-6 py-4 text-lg text-text-primary shadow-sm outline-none transition-colors focus-visible:border-primary focus-visible:ring-2 focus-visible:ring-primary/20"
            placeholder="Discrepancy reasons, etc."
          ></textarea>
        </div>

        <button
          type="button"
          class="mt-4 flex w-full items-center justify-center gap-3 rounded-[2rem] bg-primary py-5 text-lg font-bold text-white shadow-xl shadow-primary/30 transition-all hover:bg-primary/90 active:scale-[0.98]"
          @click="goToStep2"
        >
          Continue
        </button>
      </div>

      <!-- Step 2: PIN -->
      <ShiftPin
        v-else-if="currentStep === 2"
        v-model:pin-code="pinForm.pin_code"
        :form="pinForm"
        :is-closing="true"
        @back="currentStep = 1; shiftStore.clearErrors()"
        @submit="handleCloseShift"
      />

      <!-- Step 3: Z-Report -->
      <div v-else-if="zReport" class="w-full max-w-2xl space-y-5">
        <div class="z-report-print space-y-2 rounded-3xl border border-custom-border bg-surface p-6 text-sm">
          <div class="mb-4 text-center">
            <h2 class="text-lg font-black uppercase tracking-widest">Z-Report</h2>
            <p class="text-xs text-text-secondary">Shift #{{ zReport.shift_id }} · {{ zReport.reconciliation_type }}</p>
          </div>

          <div class="flex justify-between"><span class="text-text-secondary">Opening balance</span><span class="tabular-nums">{{ formatRupiah(toMinorUnits(zReport.opening_balance)) }}</span></div>
          <div class="flex justify-between"><span class="text-text-secondary">Cash sales</span><span class="tabular-nums">{{ formatRupiah(toMinorUnits(zReport.cash_sales_gross)) }}</span></div>
          <div class="flex justify-between"><span class="text-text-secondary">In-shift void</span><span class="tabular-nums">{{ formatRupiah(toMinorUnits(zReport.in_shift_void_cash_total)) }}</span></div>
          <div class="flex justify-between"><span class="text-text-secondary">Aggregator sales</span><span class="tabular-nums">{{ formatRupiah(toMinorUnits(zReport.aggregator_sales_total)) }}</span></div>
          <div class="flex justify-between"><span class="text-text-secondary">Cash in</span><span class="tabular-nums">{{ formatRupiah(toMinorUnits(zReport.cash_in_total)) }}</span></div>
          <div class="flex justify-between"><span class="text-text-secondary">Cash out</span><span class="tabular-nums">{{ formatRupiah(toMinorUnits(zReport.cash_out_total)) }}</span></div>
          <div class="flex justify-between border-t border-custom-border pt-2 font-bold"><span>Expected</span><span class="tabular-nums">{{ formatRupiah(toMinorUnits(zReport.expected_balance)) }}</span></div>
          <div class="flex justify-between font-bold"><span>Counted</span><span class="tabular-nums">{{ formatRupiah(toMinorUnits(zReport.closing_balance)) }}</span></div>
          <div class="flex justify-between text-base font-black" :class="zReport.variance_status === 'short' ? 'text-error' : zReport.variance_status === 'over' ? 'text-warning' : 'text-success'">
            <span>Variance</span>
            <span class="tabular-nums">{{ formatRupiah(toMinorUnits(zReport.variance)) }}</span>
          </div>
          <p class="pt-2 text-[10px] text-text-secondary">
            Blind close: {{ zReport.blind_close_applied ? 'ya' : 'tidak' }} · Catatan selisih:
            {{ zReport.requires_variance_note ? 'wajib' : 'tidak wajib' }}
          </p>
          <p v-if="zReport.variance_note" class="text-xs italic text-text-secondary">Catatan: {{ zReport.variance_note }}</p>
        </div>

        <div v-if="zReport.requires_variance_note && !zReport.variance_note && !noteSubmitted" class="space-y-2 rounded-2xl border border-warning/30 bg-warning/5 p-4">
          <p class="text-xs font-bold text-warning">Alasan selisih wajib diisi (tidak dapat diubah lagi).</p>
          <textarea
            v-model="varianceNoteInput"
            rows="2"
            maxlength="255"
            class="w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-xs"
            placeholder="Contoh: uang koin hilang saat hitung"
          ></textarea>
          <button
            type="button"
            class="rounded-xl bg-warning px-4 py-2 text-xs font-bold text-white disabled:opacity-40"
            :disabled="varianceNoteInput.trim().length < 5 || shiftStore.isLoading"
            @click="submitNote"
          >
            Kirim Alasan
          </button>
        </div>

        <div class="flex gap-2 print:hidden">
          <button type="button" class="flex-1 rounded-xl border border-custom-border px-4 py-3 text-xs font-semibold" @click="print">
            Cetak Z-Report
          </button>
          <button type="button" class="flex-1 rounded-xl bg-primary px-4 py-3 text-xs font-bold text-surface" @click="finish">
            Selesai
          </button>
        </div>
      </div>
    </div>
  </Teleport>
</template>

<style>
@media print {
  body * {
    visibility: hidden;
  }

  .z-report-print,
  .z-report-print * {
    visibility: visible;
  }

  .z-report-print {
    position: absolute;
    inset: 0;
    padding: 12mm;
  }
}
</style>

<style scoped>
.animate-fade-in { animation: fadeIn 0.3s ease-out forwards; }
@keyframes fadeIn { from { opacity: 0; } to { opacity: 1; } }
</style>
