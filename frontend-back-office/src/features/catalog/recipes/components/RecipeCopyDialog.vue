<script setup lang="ts">
import { computed, onBeforeUnmount, ref, useId, watch } from 'vue';
import { useModalFocus } from '@shared/composables/useModalFocus';
import { getErrorMessage } from '@shared/utils/getErrorMessage';
import { recipeApi } from '../api/recipeApi';
import { STOCK_MODE_LABELS } from '../utils/recipeLabels';
import type { RecipeOverviewRow } from '../types/recipe';
import type { StockMode } from '@/features/catalog/products/types/product';

const props = defineProps<{
  isOpen: boolean;
  /** The variant whose recipe is being replaced; never offered as a source. */
  currentVariantId: number;
  /** A direct-stock target only accepts a one-line source. */
  targetStockMode: StockMode;
  isCopying: boolean;
  errorMessage: string | null;
  validationErrors: Record<string, string[]>;
}>();

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'copy', sourceVariantId: number): void;
}>();

// ==========================================
// A11Y
// ==========================================
const titleId = useId();
const dialogPanel = ref<HTMLElement | null>(null);

useModalFocus(dialogPanel, () => props.isOpen, {
  canClose: () => !props.isCopying,
  onClose: () => emit('close'),
});

// ==========================================
// SOURCE LIST
// ==========================================
const search = ref('');
const rows = ref<RecipeOverviewRow[]>([]);
const isLoading = ref(false);
const listError = ref<string | null>(null);
const selectedId = ref<number | null>(null);

let requestToken = 0;
let searchTimer: ReturnType<typeof setTimeout> | null = null;

const fetchSources = async (): Promise<void> => {
  const token = ++requestToken;
  isLoading.value = true;
  listError.value = null;

  try {
    const response = await recipeApi.getOverview({
      search: search.value.trim() || undefined,
      has_recipe: true,
      is_active: true,
      per_page: 50,
    });
    if (token !== requestToken) return;

    rows.value = ((response.data.data ?? []) as RecipeOverviewRow[]).filter(
      (row) => row.variant_id !== props.currentVariantId,
    );

    if (!rows.value.some((row) => row.variant_id === selectedId.value)) {
      selectedId.value = null;
    }
  } catch (error: unknown) {
    if (token !== requestToken) return;
    rows.value = [];
    listError.value = getErrorMessage(error, 'Gagal memuat daftar varian.');
  } finally {
    if (token === requestToken) isLoading.value = false;
  }
};

watch(
  () => props.isOpen,
  (isOpen) => {
    if (searchTimer) {
      clearTimeout(searchTimer);
      searchTimer = null;
    }
    if (!isOpen) return;
    search.value = '';
    selectedId.value = null;
    rows.value = [];
    void fetchSources();
  },
  { immediate: true },
);

watch(search, () => {
  if (!props.isOpen) return;
  if (searchTimer) clearTimeout(searchTimer);
  searchTimer = setTimeout(() => {
    searchTimer = null;
    void fetchSources();
  }, 300);
});

onBeforeUnmount(() => {
  if (searchTimer) clearTimeout(searchTimer);
});

// ==========================================
// COMPATIBILITY
// ==========================================
/** Why a source cannot be copied onto this variant, or null when it can. */
const incompatibility = (row: RecipeOverviewRow): string | null => {
  if (row.stock_mode === 'none') return 'Produk tanpa stok';
  if (row.items.length === 0) return 'Belum ada bahan';
  if (props.targetStockMode === 'direct' && row.items.length !== 1) {
    return 'Target butuh tepat 1 baris';
  }
  return null;
};

const sourceError = computed(() => props.validationErrors.source_variant_id?.[0] ?? null);
const canSubmit = computed(() => selectedId.value !== null && !props.isCopying);

const close = (): void => {
  if (props.isCopying) return;
  emit('close');
};

const submit = (): void => {
  if (selectedId.value === null || props.isCopying) return;
  emit('copy', selectedId.value);
};
</script>

<template>
  <Teleport to="body">
    <Transition
      enter-active-class="transition duration-200"
      enter-from-class="opacity-0"
      enter-to-class="opacity-100"
      leave-active-class="transition duration-150"
      leave-from-class="opacity-100"
      leave-to-class="opacity-0"
    >
      <div
        v-if="isOpen"
        class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/40 backdrop-blur-sm"
        @click.self="close"
      >
        <div
          ref="dialogPanel"
          role="dialog"
          aria-modal="true"
          :aria-labelledby="titleId"
          tabindex="-1"
          class="w-full max-w-lg bg-surface rounded-3xl shadow-2xl overflow-hidden outline-none max-h-[90vh] flex flex-col"
        >
          <!-- Header -->
          <div class="px-6 py-5 border-b border-white/60 flex items-start justify-between gap-3 shrink-0">
            <div class="min-w-0">
              <h2 :id="titleId" class="text-lg font-bold">Salin Resep dari Varian</h2>
              <p class="text-xs text-text-secondary mt-0.5">
                Pilih varian sumber. Resep varian ini akan diganti seluruhnya.
              </p>
            </div>
            <button
              type="button"
              aria-label="Tutup dialog"
              :disabled="isCopying"
              @click="close"
              class="w-8 h-8 shrink-0 rounded-lg hover:bg-black/5 text-text-secondary flex items-center justify-center focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40 disabled:opacity-50"
            >
              <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
              </svg>
            </button>
          </div>

          <div class="px-6 py-4 space-y-3 overflow-y-auto overscroll-contain">
            <div class="rounded-xl border border-warning/20 bg-warning/10 p-3 text-[11px] text-warning">
              Versi resep bertambah setelah penyalinan. Revisi sebelumnya tetap tersimpan di
              riwayat.
            </div>

            <div
              v-if="errorMessage"
              role="alert"
              class="rounded-xl border border-error/20 bg-error/10 p-3 text-[11px] text-error"
            >
              {{ errorMessage }}
            </div>

            <!-- Search -->
            <div class="relative">
              <svg
                class="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-disabled pointer-events-none"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                viewBox="0 0 24 24"
                aria-hidden="true"
              >
                <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
              </svg>
              <input
                v-model="search"
                type="text"
                aria-label="Cari varian sumber"
                placeholder="Cari produk, varian, atau SKU…"
                class="w-full pl-10 pr-4 py-2.5 rounded-xl bg-white/60 border border-white/70 text-sm outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
              />
            </div>

            <p v-if="sourceError" role="alert" class="text-[11px] font-medium text-error">
              {{ sourceError }}
            </p>
            <p
              v-if="validationErrors.reason?.[0]"
              role="alert"
              class="text-[11px] font-medium text-error"
            >
              {{ validationErrors.reason[0] }}
            </p>

            <!-- Loading -->
            <div v-if="isLoading && rows.length === 0" class="py-8 text-center" role="status">
              <div
                class="inline-block w-6 h-6 rounded-full border-2 border-primary border-t-transparent animate-spin"
                aria-hidden="true"
              ></div>
              <p class="text-xs text-text-secondary mt-2">Memuat varian…</p>
            </div>

            <!-- List error -->
            <div v-else-if="listError" class="py-6 text-center" role="alert">
              <p class="text-xs font-semibold text-error">{{ listError }}</p>
              <button
                type="button"
                @click="fetchSources"
                class="mt-3 px-3 py-1.5 rounded-lg bg-primary text-white text-[11px] font-bold hover:opacity-90 transition"
              >
                Coba lagi
              </button>
            </div>

            <!-- Empty -->
            <div v-else-if="!isLoading && rows.length === 0" class="py-8 text-center">
              <p class="text-sm font-bold">Tidak ada varian sumber</p>
              <p class="text-xs text-text-secondary mt-1">
                {{ search ? 'Coba kata kunci lain.' : 'Belum ada varian lain yang punya resep.' }}
              </p>
            </div>

            <!-- Options -->
            <fieldset v-else class="space-y-2">
              <legend class="sr-only">Varian sumber resep</legend>
              <label
                v-for="row in rows"
                :key="row.variant_id"
                class="flex items-start gap-3 p-3 rounded-xl border transition-colors cursor-pointer"
                :class="[
                  selectedId === row.variant_id
                    ? 'border-primary/40 bg-primary/5'
                    : 'border-white/70 bg-white/40 hover:bg-white/60',
                  incompatibility(row) ? 'opacity-60 cursor-not-allowed' : '',
                ]"
              >
                <input
                  v-model="selectedId"
                  type="radio"
                  name="copy-source"
                  :value="row.variant_id"
                  :disabled="incompatibility(row) !== null || isCopying"
                  class="mt-1 accent-primary"
                />
                <span class="min-w-0">
                  <span class="block text-xs font-bold break-words">
                    {{ row.product_name }} · {{ row.variant_name }}
                  </span>
                  <span class="block text-[10px] text-text-secondary font-mono">
                    {{ row.variant_sku }}
                  </span>
                  <span class="mt-1 flex flex-wrap gap-1 text-[10px] text-text-secondary">
                    <span class="px-1.5 py-0.5 rounded bg-white/70 border border-white/70">
                      {{ row.items.length }} bahan
                    </span>
                    <span class="px-1.5 py-0.5 rounded bg-white/70 border border-white/70">
                      {{ STOCK_MODE_LABELS[row.stock_mode] }}
                    </span>
                    <span
                      v-if="incompatibility(row)"
                      class="px-1.5 py-0.5 rounded bg-warning/10 border border-warning/20 text-warning font-semibold"
                    >
                      {{ incompatibility(row) }}
                    </span>
                  </span>
                </span>
              </label>
            </fieldset>
          </div>

          <!-- Footer -->
          <div class="px-6 py-4 border-t border-white/60 flex justify-end gap-3 shrink-0">
            <button
              type="button"
              :disabled="isCopying"
              @click="close"
              class="px-5 py-2.5 rounded-xl border border-custom-border text-sm font-semibold hover:bg-white/60 transition disabled:opacity-50"
            >
              Batal
            </button>
            <button
              type="button"
              :disabled="!canSubmit"
              @click="submit"
              class="px-5 py-2.5 rounded-xl bg-primary text-white text-sm font-bold shadow hover:opacity-90 transition disabled:opacity-50 disabled:cursor-not-allowed inline-flex items-center gap-2"
            >
              <svg
                v-if="isCopying"
                class="w-3.5 h-3.5 animate-spin"
                fill="none"
                viewBox="0 0 24 24"
                aria-hidden="true"
              >
                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z" />
              </svg>
              {{ isCopying ? 'Menyalin…' : 'Salin Resep' }}
            </button>
          </div>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>
