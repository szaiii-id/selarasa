<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useShiftStore } from '@/features/shifts/stores/shiftStore';
import { formatRupiah, moneyStringFromInput, toMinorUnits } from '@shared/utils/money';
import { useCurrencyInput } from '@/features/shifts/composables/useCurrencyInput';
import type { CashierShift } from '@/features/shifts/types/shift';

const props = defineProps<{ shift: CashierShift | null }>();

const shiftStore = useShiftStore();

const view = ref<'none' | 'cash' | 'x' | 'z'>('none');
const cashType = ref<'CASH_IN' | 'CASH_OUT'>('CASH_IN');
const cashAmount = ref(0);
const cashReason = ref('');
const reconcileAmount = ref(0);
const reconcileNotes = ref('');
const reconcileSaved = ref(false);

const formattedCashAmount = useCurrencyInput(
  () => cashAmount.value,
  (value) => {
    cashAmount.value = value;
  },
);

const formattedReconcileAmount = useCurrencyInput(
  () => reconcileAmount.value,
  (value) => {
    reconcileAmount.value = value;
  },
);

const shiftId = computed(() => props.shift?.id ?? 0);
const isOpen = computed(() => props.shift?.status === 'open');
const hasZReport = computed(() => props.shift?.reconciliation_status === 'reconciled');

const money = (value: string | null | undefined): string => {
  if (value === null || value === undefined) return '-';

  try {
    return formatRupiah(toMinorUnits(value));
  } catch {
    return '-';
  }
};

watch(
  () => shiftId.value,
  () => {
    view.value = 'none';
    shiftStore.cashMovements = [];
    shiftStore.xReport = null;
    shiftStore.zReport = null;
    shiftStore.reportError = null;
    cashAmount.value = 0;
    cashReason.value = '';
    reconcileAmount.value = 0;
    reconcileNotes.value = '';
    reconcileSaved.value = false;
  },
  { immediate: true },
);

const openCash = async (): Promise<void> => {
  view.value = 'cash';
  await shiftStore.fetchCashMovements(shiftId.value);
};

const openX = async (): Promise<void> => {
  view.value = 'x';
  await shiftStore.fetchXReport(shiftId.value);
};

const openZ = async (): Promise<void> => {
  view.value = 'z';
  await shiftStore.fetchZReport(shiftId.value);
};

const submitReconcile = async (): Promise<void> => {
  const success = await shiftStore.reconcileShift(shiftId.value, {
    expected_version: props.shift?.version ?? 0,
    closing_balance: moneyStringFromInput(reconcileAmount.value),
    notes: reconcileNotes.value.trim() || null,
  });

  reconcileSaved.value = success;
};

const submitCash = async (): Promise<void> => {
  const success = await shiftStore.storeCashMovement(shiftId.value, {
    type: cashType.value,
    category: 'operational',
    amount: moneyStringFromInput(cashAmount.value),
    reason: cashReason.value.trim(),
  });

  if (success) {
    cashAmount.value = 0;
    cashReason.value = '';
  }
};
</script>

<template>
  <section v-if="shift" class="rounded-2xl border border-custom-border bg-surface p-4">
    <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
      <h4 class="text-sm font-bold uppercase tracking-wider">Rekonsiliasi Kas</h4>
      <span
        class="rounded-full px-2 py-0.5 text-[10px] font-bold uppercase"
        :class="{
          'bg-success/10 text-success': shift.reconciliation_status === 'reconciled',
          'bg-warning/10 text-warning': shift.reconciliation_status === 'pending_count',
          'bg-black/5 text-text-secondary': shift.reconciliation_status === 'open' || shift.reconciliation_status === 'legacy_unreconciled',
        }"
      >
        {{ shift.reconciliation_status }}
      </span>
    </div>

    <div class="flex flex-wrap gap-2">
      <button type="button" class="rounded-xl border border-custom-border px-3 py-1.5 text-[11px] font-semibold hover:bg-white/60" @click="openCash">
        Arus Kas Laci
      </button>
      <button v-if="isOpen" type="button" class="rounded-xl border border-custom-border px-3 py-1.5 text-[11px] font-semibold hover:bg-white/60" @click="openX">
        X-Report
      </button>
      <button v-if="hasZReport" type="button" class="rounded-xl border border-custom-border px-3 py-1.5 text-[11px] font-semibold hover:bg-white/60" @click="openZ">
        Z-Report
      </button>
    </div>

    <p v-if="shiftStore.reportError" class="mt-3 rounded-xl border border-error/30 bg-error/5 p-2 text-[11px] font-semibold text-error">
      {{ shiftStore.reportError }}
    </p>

    <p v-if="shiftStore.isReportLoading" class="mt-3 text-[11px] text-text-secondary">Memuat laporan...</p>

    <!-- Pending physical count (force-closed session) -->
    <div v-if="shift.reconciliation_status === 'pending_count'" class="mt-4 space-y-2 rounded-xl border border-warning/30 bg-warning/5 p-3">
      <p class="text-[11px] font-bold text-warning">Menunggu hitung fisik</p>
      <div class="flex flex-wrap items-end gap-2">
        <label class="text-[11px]">
          <span class="font-semibold">Closing balance</span>
          <input v-model="formattedReconcileAmount" inputmode="numeric" class="mt-1 block w-32 rounded-lg border border-custom-border bg-surface px-2 py-1 tabular-nums" placeholder="0" />
        </label>
        <label class="min-w-40 flex-1 text-[11px]">
          <span class="font-semibold">Catatan</span>
          <input v-model="reconcileNotes" maxlength="255" class="mt-1 block w-full rounded-lg border border-custom-border bg-surface px-2 py-1" />
        </label>
        <button type="button" class="rounded-lg bg-warning px-3 py-1.5 text-[11px] font-bold text-white disabled:opacity-40" :disabled="shiftStore.isLoading" @click="submitReconcile">
          Input Rekonsiliasi
        </button>
      </div>
      <p v-if="reconcileSaved" class="text-[11px] font-semibold text-success">Rekonsiliasi tersimpan; Z-Report terbit.</p>
    </div>

    <!-- Cash movements -->
    <div v-if="view === 'cash'" class="mt-4 space-y-3">
      <form v-if="isOpen" class="flex flex-wrap items-end gap-2 rounded-xl bg-background/60 p-3" @submit.prevent="submitCash">
        <label class="text-[11px]">
          <span class="font-semibold">Tipe</span>
          <select v-model="cashType" class="mt-1 block rounded-lg border border-custom-border bg-surface px-2 py-1">
            <option value="CASH_IN">Kas Masuk</option>
            <option value="CASH_OUT">Kas Keluar</option>
          </select>
        </label>
        <label class="text-[11px]">
          <span class="font-semibold">Nominal</span>
          <input v-model="formattedCashAmount" inputmode="numeric" class="mt-1 block w-28 rounded-lg border border-custom-border bg-surface px-2 py-1 tabular-nums" placeholder="0" />
        </label>
        <label class="min-w-40 flex-1 text-[11px]">
          <span class="font-semibold">Alasan</span>
          <input v-model="cashReason" maxlength="255" class="mt-1 block w-full rounded-lg border border-custom-border bg-surface px-2 py-1" />
        </label>
        <button type="submit" class="rounded-lg bg-primary px-3 py-1.5 text-[11px] font-bold text-surface disabled:opacity-40" :disabled="cashAmount <= 0 || cashReason.trim().length < 5">
          Simpan
        </button>
      </form>

      <p v-if="shiftStore.cashMovements.length === 0" class="text-[11px] text-text-secondary">Belum ada arus kas.</p>

      <ul class="space-y-1">
        <li v-for="movement in shiftStore.cashMovements" :key="movement.id" class="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-background/60 px-3 py-1.5 text-[11px]">
          <span class="font-bold" :class="movement.type === 'CASH_IN' ? 'text-success' : 'text-warning'">{{ movement.type }}</span>
          <span class="tabular-nums font-semibold">{{ money(movement.amount) }}</span>
          <span class="text-text-secondary">{{ movement.reason }}</span>
          <span v-if="movement.reverses_movement_id" class="text-text-secondary">koreksi #{{ movement.reverses_movement_id }}</span>
        </li>
      </ul>
    </div>

    <!-- X-Report -->
    <div v-if="view === 'x' && shiftStore.xReport" class="mt-4 space-y-1 text-[11px]">
      <div class="flex justify-between"><span class="text-text-secondary">Opening</span><span class="tabular-nums">{{ money(shiftStore.xReport.opening_balance) }}</span></div>
      <div class="flex justify-between"><span class="text-text-secondary">Cash sales</span><span class="tabular-nums">{{ money(shiftStore.xReport.cash_sales_gross) }}</span></div>
      <div class="flex justify-between"><span class="text-text-secondary">In-shift void</span><span class="tabular-nums">{{ money(shiftStore.xReport.in_shift_void_cash_total) }}</span></div>
      <div class="flex justify-between"><span class="text-text-secondary">Aggregator</span><span class="tabular-nums">{{ money(shiftStore.xReport.aggregator_sales_total) }}</span></div>
      <div class="flex justify-between"><span class="text-text-secondary">Cash in / out</span><span class="tabular-nums">{{ money(shiftStore.xReport.cash_in_total) }} / {{ money(shiftStore.xReport.cash_out_total) }}</span></div>
      <div class="flex justify-between border-t border-custom-border pt-1 font-black"><span>Expected</span><span class="tabular-nums">{{ money(shiftStore.xReport.expected_balance) }}</span></div>
    </div>

    <!-- Z-Report -->
    <div v-if="view === 'z' && shiftStore.zReport" class="mt-4 space-y-1 text-[11px]">
      <div class="flex justify-between"><span class="text-text-secondary">Expected</span><span class="tabular-nums">{{ money(shiftStore.zReport.expected_balance) }}</span></div>
      <div class="flex justify-between"><span class="text-text-secondary">Closing</span><span class="tabular-nums">{{ money(shiftStore.zReport.closing_balance) }}</span></div>
      <div class="flex justify-between font-bold" :class="shiftStore.zReport.variance_status === 'short' ? 'text-error' : shiftStore.zReport.variance_status === 'over' ? 'text-warning' : 'text-success'">
        <span>Variance</span><span class="tabular-nums">{{ money(shiftStore.zReport.variance) }}</span>
      </div>
      <div class="flex justify-between"><span class="text-text-secondary">Aggregator</span><span class="tabular-nums">{{ money(shiftStore.zReport.aggregator_sales_total) }}</span></div>
      <div class="flex justify-between"><span class="text-text-secondary">Pembulatan tunai</span><span class="tabular-nums">{{ money(shiftStore.zReport.cash_rounding_total) }}</span></div>
      <div class="flex justify-between"><span class="text-text-secondary">Non-tunai langsung</span><span class="tabular-nums">{{ money(shiftStore.zReport.non_cash_direct_sales_total) }}</span></div>
      <div class="flex justify-between"><span class="text-text-secondary">Void non-tunai</span><span class="tabular-nums">{{ money(shiftStore.zReport.in_shift_void_non_cash_direct_total) }}</span></div>

      <div v-if="shiftStore.zReport.payment_method_breakdown.length" class="pt-2">
        <p class="mb-1 font-bold">Rekap Metode Pembayaran (Batch)</p>
        <div v-for="row in shiftStore.zReport.payment_method_breakdown" :key="row.payment_method" class="flex justify-between">
          <span>{{ row.payment_method }} ({{ row.tender_count }})</span>
          <span class="tabular-nums">{{ money(row.amount_total) }}</span>
        </div>
      </div>

      <div v-if="shiftStore.zReport.channel_breakdown.length" class="pt-2">
        <p class="mb-1 font-bold">Per Kanal</p>
        <div v-for="row in shiftStore.zReport.channel_breakdown" :key="`${row.channel_code}-${row.payment_method}`" class="flex justify-between">
          <span>{{ row.channel_code }} · {{ row.payment_method }} ({{ row.order_count }})</span>
          <span class="tabular-nums">{{ money(row.completed_total) }}</span>
        </div>
      </div>

      <div v-if="shiftStore.zReport.post_close_voids?.has_post_close_void" class="mt-2 rounded-xl border border-warning/30 bg-warning/5 p-2">
        <p class="font-bold text-warning">Void Pasca-Tutup</p>
        <p>Tunai: {{ money(shiftStore.zReport.post_close_voids.cash_total) }} · Non-tunai: {{ money(shiftStore.zReport.post_close_voids.non_cash_direct_total) }} · Aggregator: {{ money(shiftStore.zReport.post_close_voids.aggregator_total) }}</p>
        <p>Net cash sales: {{ money(shiftStore.zReport.post_close_voids.net_cash_sales_after_post_close_void) }}</p>
        <p v-for="order in shiftStore.zReport.post_close_voids.orders" :key="order.order_id" class="text-[10px]">
          {{ order.order_number }} · {{ money(order.grand_total) }} · {{ order.void_reason }}
        </p>
      </div>
    </div>
  </section>
</template>
