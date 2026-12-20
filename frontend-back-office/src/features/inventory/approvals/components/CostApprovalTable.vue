<script setup lang="ts">
import {
  MOVEMENT_REQUEST_STATUS_META,
  type StockMovementRequest,
} from '../types/approval';
import {
  formatApiCurrency,
  formatApiNumber,
  formatSignedApiPercent,
  parseApiDecimal,
} from '@/features/inventory/shared/utils/inventoryNumber';
import {
  formatDateTimeID,
  materialNameOf,
  unitCodeOf,
} from '../utils/approvalFormat';

const props = withDefaults(
  defineProps<{
    requests: StockMovementRequest[];
    isLoading: boolean;
    errorMessage: string | null;
    /** Peta unit id → kode singkat, mis. 3 → "KOTAK". */
    unitLabels?: Record<number, string>;
    /** Ambang deviasi aktif (persen). */
    thresholdPercent?: number;
  }>(),
  { unitLabels: () => ({}), thresholdPercent: 30 },
);

defineEmits<{
  (e: 'review', request: StockMovementRequest): void;
  (e: 'retry'): void;
}>();

// ==========================================
// FORMATTER
// ==========================================
const unitCode = (unitId: number | null | undefined): string =>
  unitCodeOf(props.unitLabels, unitId);

const materialName = (request: StockMovementRequest): string =>
  materialNameOf(request);

const inputQuantityLabel = (request: StockMovementRequest): string => {
  if (request.input_qty !== null && request.input_qty !== '') {
    return `${formatApiNumber(request.input_qty)} ${unitCode(request.input_unit_id)}`.trim();
  }

  if (request.quantity !== null && request.quantity !== '') {
    return `${formatApiNumber(request.quantity)} ${request.raw_material?.unit ?? ''}`.trim();
  }

  return '—';
};

/** Harga yang diketik staf, per satuan input (mis. per KOTAK). */
const inputCostLabel = (request: StockMovementRequest): string | null => {
  if (request.unit_cost === null || request.unit_cost === '') return null;

  const unit = unitCode(request.input_unit_id);
  return `${formatApiCurrency(request.unit_cost, 2)} / ${unit || 'satuan input'}`;
};

/**
 * HPP per satuan dasar setelah konversi, diskon, dan biaya tambahan. Ini
 * angka yang dibandingkan dengan WAC, jadi tampilkan saat berbeda dari
 * harga input mentah (mis. input dalam KOTAK, WAC dalam KG).
 */
const effectiveCostLabel = (request: StockMovementRequest): string | null => {
  const snapshot = parseApiDecimal(request.unit_cost_snapshot);
  if (snapshot === null) return null;

  const raw = parseApiDecimal(request.unit_cost);
  if (raw !== null && Math.abs(raw - snapshot) < 0.005) return null;

  return `HPP ${formatApiCurrency(request.unit_cost_snapshot, 2)} / ${baseUnitLabel(request)}`;
};

const grossCostLabel = (request: StockMovementRequest): string | null => {
  if (request.gross_total_cost === null || request.gross_total_cost === '') return null;

  return `Total ${formatApiCurrency(request.gross_total_cost, 2)}`;
};

const wacLabel = (request: StockMovementRequest): string =>
  formatApiCurrency(request.wac_before, 2);

const baseUnitLabel = (request: StockMovementRequest): string =>
  request.raw_material?.unit ?? 'satuan dasar';

const varianceValue = (request: StockMovementRequest): number | null =>
  parseApiDecimal(request.variance_percent);

const isHighDeviation = (request: StockMovementRequest): boolean => {
  const variance = varianceValue(request);
  return variance !== null && Math.abs(variance) >= props.thresholdPercent;
};

const varianceTone = (request: StockMovementRequest): string => {
  const variance = varianceValue(request);
  if (variance === null) return 'text-text-secondary';

  const absolute = Math.abs(variance);
  if (absolute >= props.thresholdPercent) return 'text-error';
  return 'text-text-primary';
};

const formatDateTime = (iso: string | null): string => formatDateTimeID(iso);
</script>

<template>
  <!-- ========================================== -->
  <!-- LOADING STATE (skeleton)                   -->
  <!-- ========================================== -->
  <div v-if="isLoading && requests.length === 0" class="p-6 space-y-3" role="status" aria-label="Memuat pengajuan">
    <div v-for="row in 4" :key="row" class="h-16 rounded-2xl bg-white/40 animate-pulse"></div>
    <span class="sr-only">Memuat pengajuan biaya...</span>
  </div>

  <!-- ========================================== -->
  <!-- ERROR STATE                                -->
  <!-- ========================================== -->
  <div v-else-if="errorMessage" class="p-12 text-center">
    <div class="inline-flex items-center justify-center w-14 h-14 rounded-2xl bg-error/10 text-error mb-3">
      <svg class="w-7 h-7" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
      </svg>
    </div>
    <p class="text-sm font-semibold text-error">{{ errorMessage }}</p>
    <button
      type="button"
      class="mt-4 px-4 py-2 rounded-xl bg-primary text-white text-xs font-bold hover:opacity-90 transition"
      @click="$emit('retry')"
    >
      Coba Lagi
    </button>
  </div>

  <!-- ========================================== -->
  <!-- EMPTY STATE                                -->
  <!-- ========================================== -->
  <div v-else-if="requests.length === 0" class="p-12 text-center">
    <div class="inline-flex items-center justify-center w-14 h-14 rounded-2xl bg-success/10 text-success mb-3">
      <svg class="w-7 h-7" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
      </svg>
    </div>
    <p class="text-sm font-bold">Tidak ada pengajuan</p>
    <p class="text-xs text-text-secondary mt-1">
      Antrean kosong untuk filter ini. Pengajuan baru muncul saat harga beli melewati ambang deviasi.
    </p>
  </div>

  <!-- ========================================== -->
  <!-- TABLE (desktop)                            -->
  <!-- ========================================== -->
  <div v-else>
    <div class="hidden md:block overflow-x-auto">
      <table class="w-full text-sm">
        <caption class="sr-only">
          Daftar pengajuan biaya dengan perbandingan harga input staf terhadap WAC acuan
        </caption>
        <thead>
          <tr class="bg-white/40 text-text-secondary text-[10px] uppercase tracking-widest">
            <th scope="col" class="text-left px-6 py-4 font-bold">Bahan</th>
            <th scope="col" class="text-right px-6 py-4 font-bold">Input Staf</th>
            <th scope="col" class="text-right px-6 py-4 font-bold">WAC Acuan</th>
            <th scope="col" class="text-right px-6 py-4 font-bold">Deviasi</th>
            <th scope="col" class="text-left px-6 py-4 font-bold">Alasan Staf</th>
            <th scope="col" class="text-left px-6 py-4 font-bold">Status</th>
            <th scope="col" class="text-right px-6 py-4 font-bold w-32">Aksi</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-white/60">
          <tr
            v-for="request in requests"
            :key="request.id"
            class="hover:bg-white/40 transition align-top"
          >
            <!-- Bahan -->
            <td class="px-6 py-4">
              <p class="font-bold">{{ materialName(request) }}</p>
              <p class="text-[10px] text-disabled font-mono mt-0.5">
                {{ request.raw_material?.sku ?? `ID ${request.raw_material_id}` }}
              </p>
              <span
                v-if="request.raw_material?.category"
                class="inline-block mt-1 px-2 py-0.5 rounded-md bg-primary/10 text-primary text-[9px] font-semibold"
              >
                {{ request.raw_material.category.name }}
              </span>
            </td>

            <!-- Input staf -->
            <td class="px-6 py-4 text-right whitespace-nowrap">
              <p class="font-mono text-xs font-bold">{{ inputQuantityLabel(request) }}</p>
              <p v-if="inputCostLabel(request)" class="text-[10px] text-text-secondary mt-0.5">
                {{ inputCostLabel(request) }}
              </p>
              <p v-if="effectiveCostLabel(request)" class="text-[10px] font-semibold text-text-primary mt-0.5">
                {{ effectiveCostLabel(request) }}
              </p>
              <p v-if="grossCostLabel(request)" class="text-[10px] text-text-disabled">
                {{ grossCostLabel(request) }}
              </p>
            </td>

            <!-- WAC acuan -->
            <td class="px-6 py-4 text-right whitespace-nowrap">
              <p class="font-mono text-xs font-bold">{{ wacLabel(request) }}</p>
              <p class="text-[10px] text-text-secondary mt-0.5">/ {{ baseUnitLabel(request) }}</p>
              <span
                v-if="request.raw_material?.needs_cost_baseline"
                class="inline-block mt-1 px-2 py-0.5 rounded-md bg-warning/20 text-text-primary border border-warning/40 text-[9px] font-bold"
              >
                Perlu Baseline
              </span>
            </td>

            <!-- Deviasi -->
            <td class="px-6 py-4 text-right whitespace-nowrap">
              <p class="font-mono text-xs font-bold" :class="varianceTone(request)">
                {{ formatSignedApiPercent(request.variance_percent) }}
              </p>
              <span
                v-if="isHighDeviation(request)"
                class="inline-block mt-1 px-2 py-0.5 rounded-md bg-warning/20 text-text-primary border border-warning/40 text-[9px] font-bold"
              >
                Di atas ambang
              </span>
            </td>

            <!-- Alasan -->
            <td class="px-6 py-4 max-w-[220px]">
              <p class="text-xs text-text-secondary line-clamp-2" :title="request.reason ?? ''">
                {{ request.reason || '—' }}
              </p>
            </td>

            <!-- Status -->
            <td class="px-6 py-4 whitespace-nowrap">
              <span
                class="inline-flex items-center px-2.5 py-1 rounded-lg text-[10px] font-bold"
                :class="MOVEMENT_REQUEST_STATUS_META[request.status].badgeClass"
              >
                {{ MOVEMENT_REQUEST_STATUS_META[request.status].label }}
              </span>
              <p class="text-[10px] text-text-secondary mt-1.5">
                {{ request.requested_by?.name ?? 'Staf gudang' }}
              </p>
              <p class="text-[9px] text-text-disabled">{{ formatDateTime(request.created_at) }}</p>
            </td>

            <!-- Aksi -->
            <td class="px-6 py-4 text-right">
              <button
                v-if="request.status === 'pending'"
                type="button"
                class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-primary/10 text-primary text-xs font-bold hover:bg-primary/20 transition-colors"
                :aria-label="`Tinjau pengajuan ${materialName(request)}`"
                @click="$emit('review', request)"
              >
                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                  <path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                </svg>
                Tinjau
              </button>
              <button
                v-else
                type="button"
                class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-text-secondary text-xs font-bold hover:bg-white/60 transition-colors"
                :aria-label="`Lihat detail pengajuan ${materialName(request)}`"
                @click="$emit('review', request)"
              >
                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                  <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                  <path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
                </svg>
                Lihat
              </button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <!-- ========================================== -->
    <!-- MOBILE CARDS                               -->
    <!-- ========================================== -->
    <ul class="md:hidden divide-y divide-white/60">
      <li
        v-for="request in requests"
        :key="`card-${request.id}`"
        class="p-4 space-y-3"
      >
        <div class="flex items-start justify-between gap-3">
          <div class="min-w-0">
            <p class="font-bold text-sm truncate">{{ materialName(request) }}</p>
            <p class="text-[10px] text-disabled font-mono mt-0.5">
              {{ request.raw_material?.sku ?? `ID ${request.raw_material_id}` }}
            </p>
          </div>
          <span
            class="inline-flex items-center px-2 py-0.5 rounded-md text-[9px] font-bold shrink-0"
            :class="MOVEMENT_REQUEST_STATUS_META[request.status].badgeClass"
          >
            {{ MOVEMENT_REQUEST_STATUS_META[request.status].label }}
          </span>
        </div>

        <dl class="grid grid-cols-2 gap-2 text-xs">
          <div>
            <dt class="text-[9px] uppercase tracking-widest text-text-disabled">Input Staf</dt>
            <dd class="mt-0.5 font-mono font-bold">{{ inputQuantityLabel(request) }}</dd>
            <dd v-if="inputCostLabel(request)" class="text-[10px] text-text-secondary">
              {{ inputCostLabel(request) }}
            </dd>
            <dd v-if="effectiveCostLabel(request)" class="text-[10px] font-semibold text-text-primary">
              {{ effectiveCostLabel(request) }}
            </dd>
            <dd v-if="grossCostLabel(request)" class="text-[10px] text-text-disabled">
              {{ grossCostLabel(request) }}
            </dd>
          </div>
          <div>
            <dt class="text-[9px] uppercase tracking-widest text-text-disabled">WAC Acuan</dt>
            <dd class="mt-0.5 font-mono font-bold">{{ wacLabel(request) }}</dd>
            <dd class="text-[10px] text-text-secondary">/ {{ baseUnitLabel(request) }}</dd>
          </div>
          <div>
            <dt class="text-[9px] uppercase tracking-widest text-text-disabled">Deviasi</dt>
            <dd class="mt-0.5 font-mono font-bold" :class="varianceTone(request)">
              {{ formatSignedApiPercent(request.variance_percent) }}
            </dd>
          </div>
          <div>
            <dt class="text-[9px] uppercase tracking-widest text-text-disabled">Diajukan</dt>
            <dd class="mt-0.5 text-text-secondary">
              {{ request.requested_by?.name ?? 'Staf gudang' }}
            </dd>
            <dd class="text-[9px] text-text-disabled">{{ formatDateTime(request.created_at) }}</dd>
          </div>
        </dl>

        <div class="rounded-xl bg-white/50 border border-white/60 p-2.5">
          <p class="text-[9px] uppercase tracking-widest text-text-disabled font-bold">Alasan Staf</p>
          <p class="text-xs text-text-secondary mt-0.5">{{ request.reason || '—' }}</p>
        </div>

        <button
          type="button"
          class="w-full px-3 py-2 rounded-xl text-xs font-bold transition-colors"
          :class="
            request.status === 'pending'
              ? 'bg-primary/10 text-primary hover:bg-primary/20'
              : 'bg-white/60 text-text-secondary hover:bg-white'
          "
          @click="$emit('review', request)"
        >
          {{ request.status === 'pending' ? 'Tinjau Pengajuan' : 'Lihat Detail' }}
        </button>
      </li>
    </ul>
  </div>
</template>
