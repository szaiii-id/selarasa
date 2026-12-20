<script setup lang="ts">
import { computed } from 'vue';
import { useCurrencyFormat } from '@/shared/composables/useCurrencyFormat';
import { formatPercentDisplay } from '../utils/percent';
import {
  MARGIN_STATUS_LABELS,
  MARGIN_STATUS_TONES,
} from '../utils/recipeLabels';
import StatusBadge from './StatusBadge.vue';
import type {
  RecipeDetailSummary,
  RecipePreviewStatus,
} from '../types/recipe';

const props = defineProps<{
  /** Cost summary of the latest preview (or of the saved recipe on load). */
  summary: RecipeDetailSummary | null;
  previewStatus: RecipePreviewStatus;
  previewError: string | null;
  isPreviewing: boolean;
  /** Pending because a line is still incomplete, not because of a request. */
  isPreviewWaitingForInput: boolean;
  canSave: boolean;
  isSaving: boolean;
  saveError: string | null;
  saveErrors: Record<string, string[]>;
  reason: string;
  canCopy: boolean;
  canClear: boolean;
  successMessage: string | null;
  hasLines: boolean;
  isDirty: boolean;
  /** A write hit a 409: the version must be reloaded before any retry. */
  hasVersionConflict: boolean;
}>();

const emit = defineEmits<{
  (e: 'update:reason', value: string): void;
  (e: 'save'): void;
  (e: 'copy'): void;
  (e: 'clear'): void;
  (e: 'retry-preview'): void;
}>();

const { formatCurrency } = useCurrencyFormat();

// ==========================================
// DISPLAY HELPERS
// ==========================================
const money = (value: string | null | undefined): string => {
  if (value === null || value === undefined || value.trim() === '') return '–';
  const numeric = Number(value);
  return Number.isFinite(numeric) ? formatCurrency(numeric) : '–';
};

const isError = computed(() => props.previewStatus === 'error');

/** While a new preview runs the last numbers stay visible, dimmed. */
const isStale = computed(() => props.previewStatus !== 'ready');

const totalHpp = computed<string | null>(
  () => props.summary?.total_hpp ?? props.summary?.known_hpp_subtotal ?? null,
);
const totalIsPartial = computed(
  () => Boolean(props.summary) && props.summary?.total_hpp === null,
);

const marginStatusLabel = computed(() =>
  props.summary ? MARGIN_STATUS_LABELS[props.summary.margin_status] : '',
);
const marginStatusTone = computed(() =>
  props.summary ? MARGIN_STATUS_TONES[props.summary.margin_status] : 'neutral',
);

const foodCostComparison = computed<string | null>(() => {
  const foodCost = props.summary?.food_cost_percent;
  const target = props.summary?.target_food_cost_percent;
  if (!foodCost || !target) return null;

  const delta = Number(foodCost) - Number(target);
  if (!Number.isFinite(delta)) return null;

  return delta > 0 ? 'di atas target' : 'di bawah target';
});

const reasonError = computed(() => props.saveErrors.reason?.[0] ?? null);

// ==========================================
// BANNERS
// ==========================================
type BannerTone = 'warning' | 'info' | 'error';

interface Banner {
  key: string;
  title: string;
  message: string;
  tone: BannerTone;
}

const BANNER_TONES: Record<BannerTone, string> = {
  warning: 'bg-warning/10 border-warning/20 text-warning',
  info: 'bg-info/10 border-info/20 text-info',
  error: 'bg-error/10 border-error/20 text-error',
};

const banners = computed<Banner[]>(() => {
  const summary = props.summary;
  if (!summary) return [];

  const list: Banner[] = [];

  if (
    props.hasLines &&
    summary.cost_status !== 'complete' &&
    summary.cost_status !== 'not_applicable'
  ) {
    const uncosted = summary.uncosted_materials.length;
    list.push({
      key: 'incomplete',
      title: 'HPP Belum Lengkap',
      message:
        uncosted > 0
          ? `${uncosted} bahan belum punya biaya. Total di bawah hanya subtotal biaya yang diketahui.`
          : 'Sebagian bahan belum punya harga rata-rata. Total di bawah hanya subtotal biaya yang diketahui.',
      tone: 'warning',
    });
  }

  if (summary.margin_status === 'pricing_missing' || summary.outlet_price === null) {
    list.push({
      key: 'pricing-missing',
      title: 'Harga Outlet Belum Diatur',
      message: 'Margin dan food cost belum bisa dihitung sampai harga outlet varian ini diisi.',
      tone: 'info',
    });
  } else if (summary.margin_status === 'unpriced') {
    list.push({
      key: 'unpriced',
      title: 'Harga Outlet Nol',
      message: 'Harga outlet masih nol, sehingga margin belum bermakna.',
      tone: 'warning',
    });
  }

  if (
    summary.margin_status === 'negative' ||
    (summary.gross_margin !== null && Number(summary.gross_margin) < 0)
  ) {
    list.push({
      key: 'negative-margin',
      title: 'Margin Negatif',
      message: 'Harga outlet lebih rendah daripada HPP. Periksa harga atau komposisi resep.',
      tone: 'error',
    });
  }

  return list;
});

const onReasonInput = (event: Event): void => {
  emit('update:reason', (event.target as HTMLTextAreaElement).value);
};
</script>

<template>
  <section
    aria-labelledby="recipe-cost-heading"
    class="bg-surface/40 backdrop-blur-xl border border-white/60 rounded-3xl shadow-sm overflow-hidden"
  >
    <div class="px-5 py-4 border-b border-white/60 flex items-center justify-between gap-3">
      <div>
        <h2 id="recipe-cost-heading" class="text-sm font-bold">Ringkasan HPP</h2>
        <p class="text-[10px] text-text-secondary mt-0.5">Dihitung ulang dari draf komposisi</p>
      </div>
      <span
        v-if="isPreviewing"
        class="inline-flex items-center gap-1.5 text-[10px] font-semibold text-text-secondary"
        role="status"
      >
        <span
          class="w-3 h-3 rounded-full border-2 border-primary border-t-transparent animate-spin"
          aria-hidden="true"
        ></span>
        Menghitung
      </span>
    </div>

    <div class="p-5 space-y-5">
      <!-- ========================================== -->
      <!-- BANNERS                                    -->
      <!-- ========================================== -->
      <div v-if="banners.length" class="space-y-2">
        <div
          v-for="banner in banners"
          :key="banner.key"
          role="status"
          class="rounded-xl border p-3 text-[11px] leading-relaxed"
          :class="BANNER_TONES[banner.tone]"
        >
          <strong class="block font-bold">{{ banner.title }}</strong>
          <span class="block mt-0.5">{{ banner.message }}</span>
        </div>
      </div>

      <!-- ========================================== -->
      <!-- METRICS                                    -->
      <!-- ========================================== -->
      <div :class="isStale ? 'opacity-60 transition-opacity' : 'transition-opacity'">
        <p class="text-[10px] font-bold uppercase tracking-widest text-text-secondary">
          Total HPP
        </p>
        <p class="text-2xl font-extrabold tabular-nums mt-0.5 flex items-baseline gap-2">
          {{ money(totalHpp) }}
          <span
            v-if="totalIsPartial"
            class="text-[9px] font-bold uppercase tracking-wider text-warning"
          >
            sebagian
          </span>
        </p>

        <dl class="mt-4 grid grid-cols-2 gap-3 text-xs">
          <div class="rounded-xl bg-white/50 border border-white/60 p-2.5">
            <dt class="text-[9px] font-bold uppercase tracking-wider text-text-secondary">
              Harga outlet
            </dt>
            <dd class="font-bold tabular-nums mt-0.5">{{ money(summary?.outlet_price) }}</dd>
          </div>

          <div class="rounded-xl bg-white/50 border border-white/60 p-2.5">
            <dt class="text-[9px] font-bold uppercase tracking-wider text-text-secondary">
              Margin kotor
            </dt>
            <dd class="font-bold tabular-nums mt-0.5">{{ money(summary?.gross_margin) }}</dd>
          </div>

          <div class="rounded-xl bg-white/50 border border-white/60 p-2.5">
            <dt class="text-[9px] font-bold uppercase tracking-wider text-text-secondary">
              Food cost
            </dt>
            <dd class="font-bold tabular-nums mt-0.5">
              {{ formatPercentDisplay(summary?.food_cost_percent) }}
            </dd>
            <dd class="text-[9px] text-text-secondary mt-0.5">
              target {{ formatPercentDisplay(summary?.target_food_cost_percent) }}
              <template v-if="foodCostComparison"> · {{ foodCostComparison }}</template>
            </dd>
          </div>

          <div class="rounded-xl bg-white/50 border border-white/60 p-2.5">
            <dt class="text-[9px] font-bold uppercase tracking-wider text-text-secondary">
              Status margin
            </dt>
            <dd class="mt-1">
              <StatusBadge
                :label="marginStatusLabel || 'Belum dihitung'"
                :tone="marginStatusTone"
              />
            </dd>
          </div>
        </dl>
      </div>

      <!-- ========================================== -->
      <!-- PREVIEW STATE                              -->
      <!-- ========================================== -->
      <div
        v-if="isError"
        role="alert"
        class="rounded-xl border border-error/20 bg-error/10 p-3 text-[11px] text-error"
      >
        <p class="font-bold">Pratinjau HPP gagal.</p>
        <p class="mt-0.5">{{ previewError }}</p>
        <button
          type="button"
          @click="emit('retry-preview')"
          class="mt-2 px-3 py-1.5 rounded-lg bg-error text-white text-[10px] font-bold hover:opacity-90 transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-error/40"
        >
          Coba lagi
        </button>
      </div>

      <p
        v-else-if="isPreviewWaitingForInput"
        class="text-[10px] text-text-secondary"
        role="status"
      >
        Lengkapi bahan, satuan, dan jumlah di setiap baris untuk menghitung HPP.
      </p>

      <p v-else-if="isPreviewing" class="text-[10px] text-text-secondary" role="status">
        Menghitung HPP dari draf terbaru…
      </p>

      <!-- ========================================== -->
      <!-- REVISION REASON                            -->
      <!-- ========================================== -->
      <div>
        <label
          for="recipe-revision-reason"
          class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-1.5"
        >
          Alasan revisi <span class="font-medium normal-case tracking-normal">(opsional)</span>
        </label>
        <textarea
          id="recipe-revision-reason"
          :value="reason"
          rows="2"
          maxlength="500"
          placeholder="Mis. menyesuaikan harga bahan atau porsi."
          :aria-invalid="reasonError !== null"
          :aria-describedby="reasonError ? 'recipe-revision-reason-error' : 'recipe-revision-reason-hint'"
          @input="onReasonInput"
          class="w-full px-3 py-2 rounded-xl bg-white/60 border text-xs outline-none focus-visible:ring-2 focus-visible:ring-primary/30 resize-y"
          :class="reasonError ? 'border-error' : 'border-white/70'"
        ></textarea>
        <div class="mt-1 flex items-center justify-between gap-2">
          <p
            v-if="reasonError"
            id="recipe-revision-reason-error"
            role="alert"
            class="text-[10px] font-medium text-error"
          >
            {{ reasonError }}
          </p>
          <p v-else id="recipe-revision-reason-hint" class="text-[10px] text-text-secondary">
            Tersimpan di riwayat revisi. Wajib saat mengosongkan resep.
          </p>
          <span class="text-[10px] tabular-nums text-text-secondary shrink-0">
            {{ reason.length }}/500
          </span>
        </div>
      </div>

      <!-- ========================================== -->
      <!-- ACTIONS                                    -->
      <!-- ========================================== -->
      <div class="space-y-2">
        <button
          type="button"
          :disabled="!canSave"
          @click="emit('save')"
          class="w-full inline-flex items-center justify-center gap-2 px-4 py-2.5 rounded-xl bg-primary text-white text-xs font-bold shadow-sm hover:opacity-90 transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40 disabled:opacity-50 disabled:cursor-not-allowed"
        >
          <svg
            v-if="isSaving"
            class="w-3.5 h-3.5 animate-spin"
            fill="none"
            viewBox="0 0 24 24"
            aria-hidden="true"
          >
            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z" />
          </svg>
          {{ isSaving ? 'Menyimpan…' : 'Simpan Resep' }}
        </button>

        <p v-if="hasVersionConflict" class="text-[10px] font-medium text-warning">
          Versi resep sudah berubah. Muat ulang versi terbaru sebelum menyimpan.
        </p>
        <p v-else-if="!canSave && !isSaving" class="text-[10px] text-text-secondary">
          <template v-if="!hasLines">Tambahkan bahan untuk mulai menyusun resep.</template>
          <template v-else-if="isError">Perbaiki kesalahan pratinjau sebelum menyimpan.</template>
          <template v-else-if="previewStatus !== 'ready'">
            Simpan aktif setelah pratinjau HPP selesai.
          </template>
          <template v-else-if="!isDirty">Ubah komposisi untuk menyimpan versi baru.</template>
        </p>

        <div class="grid grid-cols-2 gap-2">
          <button
            type="button"
            :disabled="!canCopy"
            @click="emit('copy')"
            class="inline-flex items-center justify-center gap-1.5 px-3 py-2 rounded-xl border border-custom-border bg-white/50 text-[11px] font-bold hover:bg-white/80 transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40 disabled:opacity-50 disabled:cursor-not-allowed"
          >
            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
              <path stroke-linecap="round" stroke-linejoin="round" d="M8 7v8a2 2 0 002 2h6M8 7V5a2 2 0 012-2h4.586a1 1 0 01.707.293l4.414 4.414a1 1 0 01.293.707V15a2 2 0 01-2 2h-2M8 7H6a2 2 0 00-2 2v10a2 2 0 002 2h8a2 2 0 002-2v-2" />
            </svg>
            Salin dari Varian
          </button>

          <button
            type="button"
            :disabled="!canClear"
            @click="emit('clear')"
            class="inline-flex items-center justify-center gap-1.5 px-3 py-2 rounded-xl border border-error/20 bg-error/5 text-[11px] font-bold text-error hover:bg-error/10 transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-error/40 disabled:opacity-50 disabled:cursor-not-allowed"
          >
            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
              <path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
            </svg>
            Kosongkan Resep
          </button>
        </div>
      </div>

      <!-- ========================================== -->
      <!-- FEEDBACK                                    -->
      <!-- ========================================== -->
      <div
        v-if="saveError"
        role="alert"
        class="rounded-xl border border-error/20 bg-error/10 p-3 text-[11px] text-error"
      >
        {{ saveError }}
      </div>

      <p
        v-if="successMessage"
        role="status"
        class="rounded-xl border border-success/20 bg-success/10 p-3 text-[11px] font-medium text-success flex items-start gap-2"
      >
        <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true">
          <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" />
        </svg>
        {{ successMessage }}
      </p>
    </div>
  </section>
</template>
