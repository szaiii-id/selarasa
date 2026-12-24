<script setup lang="ts">
import { computed, useId } from 'vue';
import type { UserRole } from '@shared/types/auth';
import type { MovementPreview } from '@/features/inventory/types/inventory';
import {
  apiPercentChange,
  formatApiCurrency,
  formatApiNumber,
  formatApiPercent,
  formatSignedApiPercent,
  parseApiDecimal,
} from '@/features/inventory/shared/utils/inventoryNumber';

const props = defineProps<{
  preview: MovementPreview | null;
  isLoading: boolean;
  error: string | null;
  errors: Record<string, string[]>;
  userRole: UserRole | null;
  acknowledged: boolean;
  reasonLength?: number;
  hasMaterial: boolean;
}>();

const emit = defineEmits<{
  (e: 'update:acknowledged', value: boolean): void;
}>();

const headingId = useId();
const ackId = useId();

const canAcknowledge = computed(
  () => props.userRole === 'admin' || props.userRole === 'manager',
);
const isInventoryRole = computed(() => props.userRole === 'inventory');
// DL-01: valuation recap numbers are for admin/manager only.
const canViewValuation = computed(
  () => props.userRole === 'admin' || props.userRole === 'manager',
);

const wacChange = computed<number | null>(() => {
  if (!props.preview) return null;
  return apiPercentChange(props.preview.wac_before, props.preview.wac_after);
});

const wacChangeTone = computed<'up' | 'down' | 'flat'>(() => {
  if (wacChange.value === null || wacChange.value === 0) return 'flat';
  return wacChange.value > 0 ? 'up' : 'down';
});

const anomalyLevel = computed<'warning' | 'danger'>(() => {
  const variance = Math.abs(parseApiDecimal(props.preview?.variance_percent ?? null) ?? 0);
  return variance >= 100 ? 'danger' : 'warning';
});

const conversionSteps = computed(() => {
  const path = props.preview?.conversion_path ?? [];
  return path.map((hop) => ({
    key: `${hop.from_unit_id}-${hop.to_unit_id}`,
    from: hop.from_unit_code,
    to: hop.to_unit_code,
    factor: hop.factor,
    scope: hop.scope,
    direction: hop.direction,
  }));
});

const onAckChange = (event: Event) => {
  emit('update:acknowledged', (event.target as HTMLInputElement).checked);
};
</script>

<template>
  <section
    :aria-labelledby="headingId"
    class="rounded-2xl border border-gray-200 bg-white/70 p-4 sm:p-5"
  >
    <div class="flex items-center justify-between gap-2">
      <h3 :id="headingId" class="text-[10px] font-bold uppercase tracking-widest text-text-secondary">
        Pratinjau Perhitungan
      </h3>
      <span
        v-if="isLoading"
        class="inline-flex items-center gap-1.5 text-[10px] font-medium text-text-disabled"
        role="status"
      >
        <span class="w-2.5 h-2.5 rounded-full border border-primary border-t-transparent animate-spin" aria-hidden="true"></span>
        Menghitung...
      </span>
    </div>

    <!-- Error -->
    <p
      v-if="error"
      class="mt-3 p-3 rounded-xl bg-error/5 border border-error/20 text-[11px] font-medium text-error"
      role="status"
    >
      {{ error }}
    </p>

    <!-- Empty -->
    <div v-else-if="!preview && !isLoading" class="mt-4 text-center py-6">
      <div class="inline-flex items-center justify-center w-10 h-10 rounded-xl bg-primary/10 text-primary mb-2">
        <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
          <path stroke-linecap="round" stroke-linejoin="round" d="M9 7h6m-6 4h6m-6 4h4M7 3h10a2 2 0 012 2v14a2 2 0 01-2 2H7a2 2 0 01-2-2V5a2 2 0 012-2z" />
        </svg>
      </div>
      <p class="text-xs font-semibold">
        {{ hasMaterial ? 'Lengkapi jumlah dan biaya' : 'Pilih bahan untuk mulai' }}
      </p>
      <p class="text-[10px] text-text-disabled mt-1">
        {{ canViewValuation ? 'Rantai konversi, saldo, dan WAC muncul di sini.' : 'Rantai konversi dan saldo muncul di sini.' }}
      </p>
    </div>

    <!-- Result -->
    <div v-else-if="preview" class="mt-4 space-y-4" aria-live="polite" :aria-busy="isLoading">
      <!-- Anomali -->
      <div
        v-if="preview.requires_approval"
        role="status"
        class="rounded-xl border p-3"
        :class="
          anomalyLevel === 'danger'
            ? 'bg-error/10 border-error/30'
            : 'bg-warning/10 border-warning/30'
        "
      >
        <div class="flex items-start gap-2">
          <svg
            class="w-4 h-4 shrink-0 mt-0.5"
            :class="anomalyLevel === 'danger' ? 'text-error' : 'text-warning'"
            fill="none"
            stroke="currentColor"
            stroke-width="2"
            viewBox="0 0 24 24"
            aria-hidden="true"
          >
            <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
          </svg>
          <div class="min-w-0">
            <p
              class="text-[11px] font-bold"
              :class="anomalyLevel === 'danger' ? 'text-error' : 'text-warning'"
            >
              Selisih harga di luar ambang batas
            </p>
            <p class="text-[10px] text-text-secondary mt-0.5">
              Harga satuan
              <span class="font-mono font-bold">
                {{ formatSignedApiPercent(preview.variance_percent) }}
              </span>
              dari {{ canViewValuation ? 'WAC acuan' : 'harga acuan' }}. Periksa kembali angka nota.
            </p>

            <!-- Admin/manager: wajib verifikasi -->
            <div v-if="canAcknowledge" class="mt-2.5">
              <label :for="ackId" class="flex items-start gap-2 cursor-pointer">
                <input
                  :id="ackId"
                  type="checkbox"
                  :checked="acknowledged"
                  @change="onAckChange"
                  class="mt-0.5 w-3.5 h-3.5 rounded border-gray-300 text-primary focus-visible:ring-2 focus-visible:ring-primary/40"
                />
                <span class="text-[10px] font-semibold text-text-primary leading-snug">
                  Saya sudah memverifikasi angka nota ini benar
                </span>
              </label>
              <p v-if="!acknowledged" class="text-[9px] text-text-disabled mt-1 ml-5">
                Centang untuk mengaktifkan tombol simpan.
              </p>
              <p
                v-else-if="reasonLength !== undefined && reasonLength < 10"
                class="text-[9px] text-error font-medium mt-1 ml-5"
              >
                Alasan minimal 10 karakter untuk anomali ini ({{ reasonLength }}/10).
              </p>
              <p
                v-if="errors.anomaly_acknowledged"
                class="text-[10px] text-error font-medium mt-1 ml-5"
                role="alert"
              >
                {{ errors.anomaly_acknowledged[0] }}
              </p>
            </div>

            <!-- Inventory: alur approval masa depan -->
            <p
              v-else-if="isInventoryRole"
              class="mt-2 inline-flex items-center gap-1.5 px-2 py-1 rounded-lg bg-white/70 border border-warning/30 text-[10px] font-bold text-warning"
            >
              <svg class="w-3 h-3" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
              </svg>
              Kirim untuk Persetujuan Manager
            </p>
          </div>
        </div>
      </div>

      <!-- Rantai konversi -->
      <div>
        <p class="text-[9px] font-bold uppercase tracking-widest text-text-disabled mb-1.5">
          Rantai Konversi
        </p>
        <div class="rounded-xl bg-gray-50 border border-gray-100 p-3 space-y-1.5">
          <p class="text-xs font-mono font-bold">
            {{ formatApiNumber(preview.input_qty) }} {{ preview.input_unit_code ?? '—' }}
            <span class="text-text-disabled font-normal">→</span>
            {{ formatApiNumber(preview.qty_delta) }} {{ preview.base_unit_code ?? 'satuan dasar' }}
          </p>
          <ul v-if="conversionSteps.length > 0" class="space-y-1">
            <li
              v-for="step in conversionSteps"
              :key="step.key"
              class="flex items-center gap-1.5 text-[10px] text-text-secondary"
            >
              <span class="font-mono">{{ step.from }}</span>
              <span aria-hidden="true">→</span>
              <span class="font-mono">{{ step.to }}</span>
              <span class="font-mono text-text-disabled">× {{ formatApiNumber(step.factor) }}</span>
              <span
                v-if="step.scope === 'ingredient'"
                class="px-1 rounded bg-primary/10 text-primary text-[8px] font-bold"
              >
                bahan
              </span>
              <span
                v-if="step.direction === 'reverse'"
                class="px-1 rounded bg-info/10 text-info text-[8px] font-bold"
              >
                dibalik
              </span>
            </li>
          </ul>
          <p v-else class="text-[10px] text-text-disabled">
            Konversi langsung (faktor {{ formatApiNumber(preview.conversion_factor) }}).
          </p>
        </div>
      </div>

      <!-- Angka utama -->
      <dl class="space-y-2.5 text-[11px]">
        <div class="flex items-baseline justify-between gap-3">
          <dt class="text-text-secondary">Saldo</dt>
          <dd class="font-mono font-bold text-right">
            <span class="text-text-secondary">{{ formatApiNumber(preview.stock_before) }}</span>
            <span class="text-primary mx-1" aria-hidden="true">→</span>
            <span>{{ formatApiNumber(preview.stock_after) }}</span>
            <span class="text-[9px] font-medium text-text-disabled ml-1">{{ preview.base_unit_code }}</span>
          </dd>
        </div>

        <div v-if="canViewValuation && preview.unit_cost" class="flex items-baseline justify-between gap-3">
          <dt class="text-text-secondary">Biaya efektif / satuan dasar</dt>
          <dd class="font-mono font-bold text-right">
            {{ formatApiCurrency(preview.unit_cost, 2) }}
          </dd>
        </div>

        <div v-if="canViewValuation" class="flex items-baseline justify-between gap-3">
          <dt class="text-text-secondary">WAC</dt>
          <dd class="font-mono font-bold text-right">
            <span class="text-text-secondary">{{ formatApiCurrency(preview.wac_before, 2) }}</span>
            <span class="text-primary mx-1" aria-hidden="true">→</span>
            <span>{{ formatApiCurrency(preview.wac_after, 2) }}</span>
            <span
              v-if="wacChange !== null"
              class="ml-1.5 inline-flex items-center gap-0.5 text-[9px] font-bold"
              :class="{
                'text-warning': wacChangeTone === 'up',
                'text-success': wacChangeTone === 'down',
                'text-text-secondary': wacChangeTone === 'flat',
              }"
            >
              <svg class="w-2.5 h-2.5" fill="none" stroke="currentColor" stroke-width="3" viewBox="0 0 24 24" aria-hidden="true">
                <path
                  v-if="wacChangeTone === 'down'"
                  stroke-linecap="round"
                  stroke-linejoin="round"
                  d="M19 14l-7 7m0 0l-7-7m7 7V3"
                />
                <path
                  v-else
                  stroke-linecap="round"
                  stroke-linejoin="round"
                  d="M5 10l7-7m0 0l7 7m-7-7v18"
                />
              </svg>
              {{ formatSignedApiPercent(wacChange) }}
            </span>
          </dd>
        </div>

        <div v-if="canViewValuation" class="flex items-baseline justify-between gap-3">
          <dt class="text-text-secondary">Nilai persediaan</dt>
          <dd class="font-mono font-bold text-right">
            <span class="text-text-secondary">{{ formatApiCurrency(preview.value_before, 0) }}</span>
            <span class="text-primary mx-1" aria-hidden="true">→</span>
            <span>{{ formatApiCurrency(preview.value_after, 0) }}</span>
          </dd>
        </div>

        <div v-if="canViewValuation && preview.net_total_cost" class="flex items-baseline justify-between gap-3 pt-2 border-t border-gray-100">
          <dt class="text-text-secondary font-semibold">Total nota bersih</dt>
          <dd class="font-mono font-extrabold text-right">
            {{ formatApiCurrency(preview.net_total_cost, 2) }}
          </dd>
        </div>
      </dl>

      <p v-if="preview.variance_percent && !preview.requires_approval" class="text-[9px] text-text-disabled">
        Selisih harga {{ formatApiPercent(preview.variance_percent) }} dari {{ canViewValuation ? 'WAC acuan' : 'harga acuan' }}, masih dalam ambang batas.
      </p>
    </div>
  </section>
</template>
