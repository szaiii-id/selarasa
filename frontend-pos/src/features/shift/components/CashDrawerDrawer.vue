<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useShiftStore } from '@/features/shift/stores/shiftStore';
import { useAuthStore } from '@/shared/stores/authStore';
import AlertBanner from '@/shared/components/common/AlertBanner.vue';
import { formatRupiah, moneyStringFromInput, toMinorUnits } from '@shared/utils/money';
import { useCurrencyInput } from '@/features/shift/composables/useCurrencyInput';
import { useModalFocus } from '@shared/composables/useModalFocus';
import type { CashMovementPayload } from '@/features/shift/types/shift';

const props = defineProps<{ isOpen: boolean }>();

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'shift-ended'): void;
}>();

const shiftStore = useShiftStore();
const authStore = useAuthStore();

const panel = ref<HTMLElement | null>(null);

useModalFocus(panel, () => props.isOpen, { onClose: () => emit('close') });

const form = ref({
  type: 'CASH_IN' as 'CASH_IN' | 'CASH_OUT',
  category: 'float',
  amount: 0,
  reason: '',
  reference_note: '',
  approval_username: '',
  approval_pin: '',
});

const formattedAmount = useCurrencyInput(
  () => form.value.amount,
  (value) => {
    form.value.amount = value;
  },
);

const reversingId = ref<number | null>(null);
const reverseReason = ref('');
const reverseApprovalUsername = ref('');
const reverseApprovalPin = ref('');

const thresholdMinor = computed(() =>
  toMinorUnits(shiftStore.reconciliationPolicy?.cash_out_approval_threshold ?? '100000.00'),
);

const isCashier = computed(() => authStore.user?.role === 'cashier');

const needsApproval = computed(
  () =>
    isCashier.value &&
    form.value.type === 'CASH_OUT' &&
    BigInt(form.value.amount) * 100n > thresholdMinor.value,
);

const reverseNeedsApproval = computed(() => {
  const movement = shiftStore.cashMovements.find((row) => row.id === reversingId.value);

  return (
    isCashier.value &&
    movement?.type === 'CASH_IN' &&
    toMinorUnits(movement.amount) > thresholdMinor.value
  );
});

const canSubmit = computed(
  () =>
    form.value.amount > 0 &&
    form.value.reason.trim().length >= 5 &&
    (!needsApproval.value ||
      (form.value.approval_username.trim() !== '' && form.value.approval_pin.length === 6)),
);

const resetForm = (): void => {
  form.value = {
    type: 'CASH_IN',
    category: 'float',
    amount: 0,
    reason: '',
    reference_note: '',
    approval_username: '',
    approval_pin: '',
  };
  reversingId.value = null;
  reverseReason.value = '';
  reverseApprovalUsername.value = '';
  reverseApprovalPin.value = '';
};

const submit = async (): Promise<void> => {
  if (!canSubmit.value) return;

  const payload: CashMovementPayload = {
    type: form.value.type,
    category: form.value.category,
    amount: moneyStringFromInput(form.value.amount),
    reason: form.value.reason.trim(),
    reference_note: form.value.reference_note.trim() || null,
    approval_username: needsApproval.value ? form.value.approval_username.trim() : null,
    approval_pin: needsApproval.value ? form.value.approval_pin : null,
  };

  const success = await shiftStore.recordCashMovement(payload);

  if (success) {
    resetForm();
    return;
  }

  if (shiftStore.errorCode === 'shift_not_open' || shiftStore.errorCode === 'no_open_shift') {
    emit('shift-ended');
  }
};

const startReverse = (movementId: number): void => {
  reversingId.value = movementId;
  reverseReason.value = '';
  reverseApprovalUsername.value = '';
  reverseApprovalPin.value = '';
};

const submitReverse = async (): Promise<void> => {
  if (reversingId.value === null || reverseReason.value.trim().length < 5) return;

  const success = await shiftStore.reverseCashMovement(reversingId.value, {
    reason: reverseReason.value.trim(),
    approval_username: reverseNeedsApproval.value ? reverseApprovalUsername.value.trim() : null,
    approval_pin: reverseNeedsApproval.value ? reverseApprovalPin.value : null,
  });

  if (success) {
    reversingId.value = null;
    reverseReason.value = '';
  }
};

watch(
  () => props.isOpen,
  (isOpen) => {
    if (!isOpen) {
      shiftStore.clearErrors();
      return;
    }

    resetForm();
    void shiftStore.fetchCashMovements();
  },
  { immediate: true },
);
</script>

<template>
  <Teleport to="body">
    <div
      v-if="isOpen"
      class="fixed inset-0 z-[150] flex justify-end bg-black/40 backdrop-blur-sm"
      @click.self="emit('close')"
    >
      <div
        ref="panel"
        role="dialog"
        aria-modal="true"
        aria-labelledby="cash-drawer-title"
        tabindex="-1"
        class="flex h-full w-full max-w-md flex-col bg-surface shadow-2xl outline-none"
      >
        <header class="flex items-center justify-between border-b border-custom-border/50 p-5">
          <div>
            <h2 id="cash-drawer-title" class="text-sm font-bold">Arus Kas Laci</h2>
            <p class="mt-0.5 text-[11px] text-text-secondary">Kas masuk / keluar operasional</p>
          </div>
          <button type="button" class="rounded-xl border border-custom-border px-3 py-1.5 text-[11px] font-semibold hover:bg-white/60" @click="emit('close')">
            Tutup
          </button>
        </header>

        <div class="flex-1 space-y-4 overflow-y-auto p-5">
          <AlertBanner v-if="shiftStore.errorMessage" :message="shiftStore.errorMessage" type="error" />

          <!-- New movement -->
          <section class="space-y-3 rounded-2xl border border-custom-border p-4">
            <h3 class="text-sm font-bold">Catat Kas</h3>

            <div class="grid grid-cols-2 gap-2">
              <label class="text-xs">
                <span class="font-semibold">Tipe</span>
                <select v-model="form.type" class="mt-1 w-full rounded-xl border border-custom-border bg-surface px-3 py-2">
                  <option value="CASH_IN">Kas Masuk</option>
                  <option value="CASH_OUT">Kas Keluar</option>
                </select>
              </label>
              <label class="text-xs">
                <span class="font-semibold">Kategori</span>
                <select v-model="form.category" class="mt-1 w-full rounded-xl border border-custom-border bg-surface px-3 py-2">
                  <option value="float">Modal receh</option>
                  <option value="petty_purchase">Belanja operasional</option>
                  <option value="safe_deposit">Setoran brankas</option>
                  <option value="other">Lainnya</option>
                </select>
              </label>
            </div>

            <label class="block text-xs">
              <span class="font-semibold">Nominal</span>
              <input
                v-model="formattedAmount"
                type="text"
                inputmode="numeric"
                class="mt-1 w-full rounded-xl border border-custom-border bg-surface px-3 py-2 tabular-nums"
                placeholder="0"
              />
            </label>

            <label class="block text-xs">
              <span class="font-semibold">Alasan (5–255)</span>
              <textarea v-model="form.reason" rows="2" maxlength="255" class="mt-1 w-full rounded-xl border border-custom-border bg-surface px-3 py-2"></textarea>
            </label>

            <label class="block text-xs">
              <span class="font-semibold">Nomor nota (opsional)</span>
              <input v-model="form.reference_note" maxlength="64" class="mt-1 w-full rounded-xl border border-custom-border bg-surface px-3 py-2" />
            </label>

            <div v-if="needsApproval" class="space-y-2 rounded-xl border border-warning/30 bg-warning/5 p-3">
              <p class="text-[11px] font-bold text-warning">Otorisasi Supervisor (di atas ambang)</p>
              <input v-model="form.approval_username" placeholder="Username supervisor" class="w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-xs" />
              <input v-model="form.approval_pin" type="password" maxlength="6" placeholder="PIN 6 digit" class="w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-xs" />
            </div>

            <button
              type="button"
              class="w-full rounded-xl bg-primary px-4 py-2.5 text-xs font-bold text-surface disabled:opacity-40"
              :disabled="!canSubmit || shiftStore.isLoading"
              @click="submit"
            >
              Simpan Kas
            </button>
          </section>

          <!-- History -->
          <section class="space-y-2">
            <h3 class="text-sm font-bold">Riwayat Shift Ini</h3>

            <p v-if="shiftStore.cashMovements.length === 0" class="py-6 text-center text-xs text-text-secondary">
              Belum ada arus kas.
            </p>

            <div v-for="movement in shiftStore.cashMovements" :key="movement.id" class="rounded-xl border border-custom-border p-3 text-xs">
              <div class="flex items-center justify-between gap-2">
                <span class="rounded-full px-2 py-0.5 text-[10px] font-bold uppercase" :class="movement.type === 'CASH_IN' ? 'bg-success/10 text-success' : 'bg-warning/10 text-warning'">
                  {{ movement.type === 'CASH_IN' ? 'Masuk' : 'Keluar' }}
                </span>
                <span class="font-bold tabular-nums">{{ formatRupiah(toMinorUnits(movement.amount)) }}</span>
              </div>
              <p class="mt-1 text-text-secondary">{{ movement.reason }}</p>
              <p class="text-[10px] text-text-secondary">
                {{ new Date(movement.occurred_at).toLocaleString('id-ID') }}
                <template v-if="movement.reverses_movement_id"> · koreksi #{{ movement.reverses_movement_id }}</template>
              </p>

              <button
                v-if="movement.reverses_movement_id === null && !shiftStore.cashMovements.some((row) => row.reverses_movement_id === movement.id)"
                type="button"
                class="mt-1 text-[10px] font-semibold text-error"
                @click="startReverse(movement.id)"
              >
                Batalkan Entri
              </button>

              <div v-if="reversingId === movement.id" class="mt-2 space-y-2 rounded-lg bg-background/60 p-2">
                <input v-model="reverseReason" placeholder="Alasan pembatalan (5–255)" class="w-full rounded-lg border border-custom-border bg-surface px-2 py-1 text-[11px]" />
                <template v-if="reverseNeedsApproval">
                  <input v-model="reverseApprovalUsername" placeholder="Username supervisor" class="w-full rounded-lg border border-custom-border bg-surface px-2 py-1 text-[11px]" />
                  <input v-model="reverseApprovalPin" type="password" maxlength="6" placeholder="PIN supervisor" class="w-full rounded-lg border border-custom-border bg-surface px-2 py-1 text-[11px]" />
                </template>
                <div class="flex gap-2">
                  <button type="button" class="rounded-lg bg-error px-3 py-1 text-[10px] font-bold text-white disabled:opacity-40" :disabled="reverseReason.trim().length < 5" @click="submitReverse">
                    Konfirmasi
                  </button>
                  <button type="button" class="rounded-lg border border-custom-border px-3 py-1 text-[10px] font-semibold" @click="reversingId = null">
                    Batal
                  </button>
                </div>
              </div>
            </div>
          </section>
        </div>
      </div>
    </div>
  </Teleport>
</template>
