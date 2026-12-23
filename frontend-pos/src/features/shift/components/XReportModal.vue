<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useShiftStore } from '@/features/shift/stores/shiftStore';
import { useAuthStore } from '@/shared/stores/authStore';
import AlertBanner from '@/shared/components/common/AlertBanner.vue';
import { formatRupiah, toMinorUnits } from '@shared/utils/money';
import { useModalFocus } from '@shared/composables/useModalFocus';

const props = defineProps<{ isOpen: boolean }>();

const emit = defineEmits<{ (e: 'close'): void }>();

const shiftStore = useShiftStore();
const authStore = useAuthStore();
const panel = ref<HTMLElement | null>(null);

const approvalUsername = ref('');
const approvalPin = ref('');

useModalFocus(panel, () => props.isOpen, { onClose: () => close() });

const isCashier = computed(() => authStore.user?.role === 'cashier');
const report = computed(() => shiftStore.xReport);

const canRequest = computed(
  () =>
    !isCashier.value ||
    (approvalUsername.value.trim() !== '' && approvalPin.value.length === 6),
);

const load = async (): Promise<void> => {
  await shiftStore.fetchXReport(
    isCashier.value
      ? { approval_username: approvalUsername.value.trim(), approval_pin: approvalPin.value }
      : {},
  );
};

const close = (): void => {
  shiftStore.xReport = null;
  shiftStore.clearErrors();
  approvalUsername.value = '';
  approvalPin.value = '';
  emit('close');
};

watch(
  () => props.isOpen,
  (isOpen) => {
    if (!isOpen) return;

    shiftStore.clearErrors();
    approvalUsername.value = '';
    approvalPin.value = '';

    if (!isCashier.value) {
      void load();
    }
  },
  { immediate: true },
);
</script>

<template>
  <Teleport to="body">
    <div
      v-if="isOpen"
      class="fixed inset-0 z-[150] flex items-center justify-center bg-black/40 p-4 backdrop-blur-sm"
      @click.self="close"
    >
      <div
        ref="panel"
        role="dialog"
        aria-modal="true"
        aria-labelledby="x-report-title"
        tabindex="-1"
        class="max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-2xl bg-surface p-6 shadow-2xl outline-none"
      >
        <header class="mb-4 flex items-center justify-between">
          <div>
            <h2 id="x-report-title" class="text-sm font-bold">X-Report</h2>
            <p class="text-[11px] text-text-secondary">Ringkasan live shift berjalan (tidak menutup shift).</p>
          </div>
          <button type="button" class="rounded-xl border border-custom-border px-3 py-1.5 text-[11px] font-semibold" @click="close">
            Tutup
          </button>
        </header>

        <AlertBanner v-if="shiftStore.errorMessage" :message="shiftStore.errorMessage" type="error" />

        <!-- Supervisor gate for cashiers -->
        <section v-if="isCashier && !report" class="space-y-3 rounded-2xl border border-warning/30 bg-warning/5 p-4">
          <p class="text-xs font-bold text-warning">Otorisasi Supervisor diperlukan.</p>
          <input v-model="approvalUsername" placeholder="Username supervisor" class="w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-xs" />
          <input v-model="approvalPin" type="password" maxlength="6" placeholder="PIN 6 digit" class="w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-xs" />
          <button
            type="button"
            class="w-full rounded-xl bg-primary px-4 py-2.5 text-xs font-bold text-surface disabled:opacity-40"
            :disabled="!canRequest || shiftStore.isLoading"
            @click="load"
          >
            Tampilkan X-Report
          </button>
        </section>

        <section v-if="report" class="space-y-2 text-xs">
          <div class="flex justify-between"><span class="text-text-secondary">Opening</span><span class="tabular-nums">{{ formatRupiah(toMinorUnits(report.opening_balance)) }}</span></div>
          <div class="flex justify-between"><span class="text-text-secondary">Penjualan tunai</span><span class="tabular-nums">{{ formatRupiah(toMinorUnits(report.cash_sales_gross)) }}</span></div>
          <div class="flex justify-between"><span class="text-text-secondary">Void in-shift</span><span class="tabular-nums">{{ formatRupiah(toMinorUnits(report.in_shift_void_cash_total)) }}</span></div>
          <div class="flex justify-between"><span class="text-text-secondary">Aggregator</span><span class="tabular-nums">{{ formatRupiah(toMinorUnits(report.aggregator_sales_total)) }}</span></div>
          <div class="flex justify-between"><span class="text-text-secondary">Kas masuk</span><span class="tabular-nums">{{ formatRupiah(toMinorUnits(report.cash_in_total)) }}</span></div>
          <div class="flex justify-between"><span class="text-text-secondary">Kas keluar</span><span class="tabular-nums">{{ formatRupiah(toMinorUnits(report.cash_out_total)) }}</span></div>
          <div class="flex justify-between border-t border-custom-border pt-2 text-sm font-black"><span>Expected</span><span class="tabular-nums">{{ formatRupiah(toMinorUnits(report.expected_balance)) }}</span></div>

          <div v-if="report.channel_breakdown.length" class="pt-2">
            <p class="mb-1 font-bold">Per Kanal</p>
            <div v-for="row in report.channel_breakdown" :key="`${row.channel_code}-${row.payment_method}`" class="flex justify-between text-[11px]">
              <span>{{ row.channel_code }} · {{ row.payment_method }} ({{ row.order_count }})</span>
              <span class="tabular-nums">{{ formatRupiah(toMinorUnits(row.completed_total)) }}</span>
            </div>
          </div>

          <div v-if="report.handover_segments.length" class="pt-2">
            <p class="mb-1 font-bold">Segmen Handover</p>
            <div v-for="(segment, index) in report.handover_segments" :key="index" class="flex justify-between text-[11px]">
              <span>Segmen {{ index + 1 }}</span>
              <span class="tabular-nums">
                expected {{ formatRupiah(toMinorUnits(segment.expected_balance)) }} ·
                variance {{ segment.variance !== null ? formatRupiah(toMinorUnits(segment.variance)) : '-' }}
              </span>
            </div>
          </div>
        </section>
      </div>
    </div>
  </Teleport>
</template>
