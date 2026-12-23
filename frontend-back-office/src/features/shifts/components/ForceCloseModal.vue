<script setup lang="ts">
import { ref, watch } from 'vue';
import type { CashierShift, ForceClosePayload } from '@/features/shifts/types/shift';
import { useDateFormat } from '@/shared/composables/useDateFormat';
import { useUserInitials } from '@/shared/composables/useUserInitials';
import { useCurrencyInput } from '@/features/shifts/composables/useCurrencyInput';
import { formatRupiah, moneyStringFromInput, toMinorUnits } from '@shared/utils/money';

const { formatDateTime } = useDateFormat();
const { getInitials } = useUserInitials();

const props = defineProps<{
  isOpen: boolean;
  isLoading: boolean;
  shift: CashierShift | null;
  errors: Record<string, string[]>;
}>();

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'submit', payload: ForceClosePayload): void;
}>();

const mode = ref<'count' | 'pending'>('count');
const closingBalance = ref(0);
const notes = ref('');

const formattedClosingBalance = useCurrencyInput(
  () => closingBalance.value,
  (value) => {
    closingBalance.value = value;
  },
);

watch(
  () => props.isOpen,
  (isOpen) => {
    if (!isOpen) return;

    mode.value = 'count';
    closingBalance.value = 0;
    notes.value = '';
  },
);

const submit = (): void => {
  emit('submit', {
    expected_version: props.shift?.version ?? 0,
    closing_balance: mode.value === 'pending' ? null : moneyStringFromInput(closingBalance.value),
    notes: notes.value.trim(),
  });
};
</script>

<template>
  <Transition name="modal">
    <div
      v-if="isOpen"
      class="fixed inset-0 z-50 flex items-center justify-center bg-text-primary/40 p-4 backdrop-blur-sm"
      @mousedown.self="$emit('close')"
    >
      <div class="flex max-h-[90vh] w-full max-w-md flex-col overflow-hidden rounded-[2rem] bg-surface shadow-xl">
        <div class="flex items-center justify-between border-b border-custom-border bg-error/5 px-6 py-5">
          <div>
            <h3 class="text-xl font-bold text-text-primary">Force Close Shift</h3>
            <p class="mt-1 text-xs font-medium text-error">This action closes the shift immediately</p>
          </div>
          <button
            type="button"
            aria-label="Close dialog"
            class="rounded-full p-2 text-text-secondary transition-colors hover:bg-custom-border/50 hover:text-text-primary"
            :disabled="isLoading"
            @click="$emit('close')"
          >
            <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
            </svg>
          </button>
        </div>

        <div class="overflow-y-auto p-6">
          <div v-if="shift" class="mb-5 rounded-xl border border-custom-border bg-background p-4">
            <div class="mb-3 flex items-center gap-3">
              <div class="flex h-10 w-10 items-center justify-center rounded-full bg-primary/10">
                <span class="text-sm font-bold text-primary">{{ getInitials(shift.user?.name) }}</span>
              </div>
              <div>
                <p class="font-medium text-text-primary">{{ shift.user?.name || 'Unknown' }}</p>
                <p class="text-xs text-text-secondary">
                  {{ shift.shift?.name || '-' }} • Started {{ formatDateTime(shift.started_at) }}
                </p>
              </div>
            </div>
            <div class="flex justify-between text-sm">
              <span class="text-text-secondary">Opening Balance:</span>
              <span class="font-semibold text-text-primary">{{ formatRupiah(toMinorUnits(shift.opening_balance)) }}</span>
            </div>
            <div class="mt-1 flex justify-between text-xs text-text-secondary">
              <span>Versi shift:</span>
              <span>#{{ shift.version }} · {{ shift.reconciliation_status }}</span>
            </div>
          </div>

          <form class="space-y-5" @submit.prevent="submit">
            <fieldset class="space-y-2">
              <legend class="mb-1 block text-sm font-semibold text-text-primary">Mode penutupan</legend>
              <label class="flex items-start gap-2 rounded-xl border border-custom-border p-3 text-xs">
                <input v-model="mode" type="radio" value="count" class="mt-0.5" />
                <span>
                  <strong class="block">Hitung fisik sekarang</strong>
                  Isi jumlah uang di laci; Z-Report langsung terbit.
                </span>
              </label>
              <label class="flex items-start gap-2 rounded-xl border border-custom-border p-3 text-xs">
                <input v-model="mode" type="radio" value="pending" class="mt-0.5" />
                <span>
                  <strong class="block">Putus sesi dulu (hitung belakangan)</strong>
                  Shift ditutup sebagai <em>pending count</em>; rekonsiliasi dilakukan nanti.
                </span>
              </label>
            </fieldset>

            <div v-if="mode === 'count'">
              <label class="mb-1.5 block text-sm font-semibold text-text-primary">
                Physical Cash Count <span class="text-error">*</span>
              </label>
              <input
                v-model="formattedClosingBalance"
                type="text"
                inputmode="numeric"
                placeholder="0"
                class="w-full rounded-xl border bg-background px-4 py-2.5 text-text-primary outline-none placeholder-text-secondary/50 transition-colors focus-visible:ring-2 focus-visible:ring-primary/50"
                :class="errors.closing_balance ? 'border-error' : 'border-custom-border focus:border-primary'"
                :disabled="isLoading"
              />
              <p v-if="errors.closing_balance" class="mt-1.5 text-sm font-medium text-error">
                {{ errors.closing_balance[0] }}
              </p>
            </div>

            <div>
              <label class="mb-1.5 block text-sm font-semibold text-text-primary">
                Reason <span class="text-error">*</span>
              </label>
              <textarea
                v-model="notes"
                rows="3"
                maxlength="500"
                placeholder="Device crash, cashier unreachable, ..."
                class="w-full resize-none rounded-xl border bg-background px-4 py-2.5 text-text-primary outline-none transition-colors focus-visible:ring-2 focus-visible:ring-primary/50"
                :class="errors.notes ? 'border-error' : 'border-custom-border focus:border-primary'"
                :disabled="isLoading"
              ></textarea>
              <p v-if="errors.notes" class="mt-1.5 text-sm font-medium text-error">{{ errors.notes[0] }}</p>
            </div>

            <div class="flex gap-2">
              <button
                type="button"
                class="flex-1 rounded-xl border border-custom-border px-4 py-3 text-sm font-semibold text-text-primary transition hover:bg-background disabled:opacity-40"
                :disabled="isLoading"
                @click="$emit('close')"
              >
                Cancel
              </button>
              <button
                type="submit"
                class="flex-1 rounded-xl bg-error px-4 py-3 text-sm font-bold text-white shadow-lg shadow-error/20 transition hover:bg-error/90 disabled:opacity-40"
                :disabled="isLoading || notes.trim().length < 5"
              >
                {{ isLoading ? 'Processing...' : mode === 'pending' ? 'Putus Sesi Shift' : 'Force Close & Reconcile' }}
              </button>
            </div>
          </form>
        </div>
      </div>
    </div>
  </Transition>
</template>
