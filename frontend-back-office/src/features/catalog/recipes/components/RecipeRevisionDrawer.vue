<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue';
import { useModalFocus } from '@shared/composables/useModalFocus';
import { useDateFormat } from '@/shared/composables/useDateFormat';
import { useMaterialOptions } from '@/features/inventory/materials/composables/useMaterialOptions';
import { useUnitStore } from '@/features/inventory/units/stores/unitStore';
import { useRecipeRevisionStore } from '../stores/recipeRevisionStore';
import { formatQtyDisplay } from '../utils/qty';
import { formatPercentDisplay } from '../utils/percent';
import {
  REVISION_CHANGE_LABELS,
  REVISION_CHANGE_TONES,
} from '../utils/recipeLabels';
import StatusBadge from './StatusBadge.vue';
import type {
  RecipeRevisionChangedLine,
  RecipeRevisionDiffLine,
  RecipeRevisionListItem,
} from '../types/recipe';

/**
 * Read-only revision history of one variant's recipe: paginated list on the
 * left, selected snapshot + diff on the right. Every role that may read the
 * recipe may open it; the snapshot carries no rupiah, so inventory sees the
 * same composition without any money field.
 */
const props = defineProps<{
  isOpen: boolean;
  variantId: number;
  /** "Produk · Varian" of the builder this drawer belongs to. */
  variantLabel: string;
}>();

const emit = defineEmits<{
  (e: 'close'): void;
}>();

// ==========================================
// A11Y
// ==========================================
const titleId = useId();
const drawerPanel = ref<HTMLElement | null>(null);

useModalFocus(drawerPanel, () => props.isOpen, {
  onClose: () => emit('close'),
});

// ==========================================
// STORES
// ==========================================
const store = useRecipeRevisionStore();
const unitStore = useUnitStore();
const materialOptionsState = useMaterialOptions();
const { formatDateTime } = useDateFormat();

// ==========================================
// LABELS
// ==========================================
/** Snapshot and diff lines only carry ids: resolve them, fall back to the id. */
const materialLabels = computed(
  () => new Map(materialOptionsState.options.value.map((option) => [option.value, option.label])),
);

const materialLabel = (materialId: number): string =>
  materialLabels.value.get(materialId) ?? `Bahan #${materialId}`;

const unitLabel = (unitId: number): string =>
  unitStore.unitById.get(unitId)?.code ?? `Satuan #${unitId}`;

const actorLabel = (revision: RecipeRevisionListItem): string => {
  if (revision.changed_by_name) return revision.changed_by_name;
  if (revision.changed_by !== null) return `Pengguna #${revision.changed_by}`;
  return 'Sistem';
};

// ==========================================
// DIFF GROUPS
// ==========================================
type DiffGroupKey = 'added' | 'removed' | 'changed';

interface DiffGroup {
  key: DiffGroupKey;
  label: string;
  symbol: string;
  lines: Array<RecipeRevisionDiffLine | RecipeRevisionChangedLine>;
}

/** Green / red / yellow, always paired with the group label and a symbol. */
const GROUP_CLASSES: Record<DiffGroupKey, string> = {
  added: 'border-success/25 bg-success/5',
  removed: 'border-error/25 bg-error/5',
  changed: 'border-warning/25 bg-warning/5',
};

const GROUP_HEADING_CLASSES: Record<DiffGroupKey, string> = {
  added: 'text-success',
  removed: 'text-error',
  changed: 'text-warning',
};

const GROUP_CHIP_CLASSES: Record<DiffGroupKey, string> = {
  added: 'bg-success/10 text-success border-success/20',
  removed: 'bg-error/10 text-error border-error/20',
  changed: 'bg-warning/10 text-warning border-warning/20',
};

const GROUP_META: Record<DiffGroupKey, { label: string; symbol: string }> = {
  added: { label: 'Ditambah', symbol: '+' },
  removed: { label: 'Dihapus', symbol: '−' },
  changed: { label: 'Diubah', symbol: '~' },
};

const diffGroups = computed<DiffGroup[]>(() => {
  const diff = store.detail?.diff;
  if (!diff) return [];

  const groups: DiffGroup[] = [
    { key: 'added', ...GROUP_META.added, lines: diff.added },
    { key: 'removed', ...GROUP_META.removed, lines: diff.removed },
    { key: 'changed', ...GROUP_META.changed, lines: diff.changed },
  ];

  return groups.filter((group) => group.lines.length > 0);
});

const hasDiff = computed<boolean>(() => diffGroups.value.length > 0);

const isChangedLine = (line: RecipeRevisionDiffLine | RecipeRevisionChangedLine): line is RecipeRevisionChangedLine =>
  'previous_net_qty' in line;

const snapshot = computed(() => store.detail?.items_snapshot ?? []);

// ==========================================
// ACTIONS
// ==========================================
const retryList = (): void => {
  if (props.variantId > 0) void store.loadRevisions(props.variantId, store.pagination.current_page);
};

const retryDetail = (): void => {
  const revisionId = store.selectedRevisionId;
  if (props.variantId > 0 && revisionId !== null) {
    void store.selectRevision(props.variantId, revisionId);
  }
};

const goToPage = (page: number): void => {
  if (props.variantId <= 0) return;
  if (page < 1 || page > store.pagination.last_page) return;
  void store.loadRevisions(props.variantId, page);
};

const selectRevision = (revisionId: number): void => {
  if (props.variantId <= 0) return;
  void store.selectRevision(props.variantId, revisionId);
};

// ==========================================
// LIFECYCLE
// ==========================================
watch(
  () => props.isOpen,
  (open) => {
    if (!open) return;

    store.reset();
    if (props.variantId > 0) void store.loadRevisions(props.variantId);

    // Labels for the snapshot: names and unit codes are not part of the payload.
    void materialOptionsState.load();
    void unitStore.fetchUnits({ all: 'true' });
  },
);

watch(
  () => props.variantId,
  (variantId) => {
    if (props.isOpen && variantId > 0) void store.loadRevisions(variantId);
  },
);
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
        class="fixed inset-0 z-[150] flex justify-end bg-black/40 backdrop-blur-sm"
        @click.self="emit('close')"
      >
        <Transition
          appear
          enter-active-class="transition duration-300"
          enter-from-class="translate-x-full"
          enter-to-class="translate-x-0"
          leave-active-class="transition duration-200"
          leave-from-class="translate-x-0"
          leave-to-class="translate-x-full"
        >
          <aside
            v-if="isOpen"
            ref="drawerPanel"
            role="dialog"
            aria-modal="true"
            :aria-labelledby="titleId"
            tabindex="-1"
            class="w-full max-w-4xl h-full bg-surface shadow-2xl flex flex-col outline-none"
          >
            <!-- ========================================== -->
            <!-- HEADER                                     -->
            <!-- ========================================== -->
            <header class="px-5 sm:px-6 py-4 border-b border-white/60 flex items-start justify-between gap-4 shrink-0">
              <div class="min-w-0">
                <h2 :id="titleId" class="text-lg font-bold flex items-center gap-2">
                  <svg class="w-5 h-5 text-primary shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                  </svg>
                  Riwayat Revisi
                </h2>
                <p class="text-xs text-text-secondary mt-1 break-words">
                  {{ variantLabel || 'Resep varian' }} · baca saja, tanpa nominal rupiah
                </p>
              </div>

              <button
                type="button"
                aria-label="Tutup riwayat revisi"
                class="w-8 h-8 rounded-lg hover:bg-black/5 text-text-secondary flex items-center justify-center shrink-0 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
                @click="emit('close')"
              >
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                  <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
                </svg>
              </button>
            </header>

            <!-- ========================================== -->
            <!-- BODY: list + selected revision             -->
            <!-- ========================================== -->
            <div class="flex-1 min-h-0 grid grid-cols-1 grid-rows-[auto_minmax(0,1fr)] md:grid-cols-[280px_minmax(0,1fr)] md:grid-rows-1">

              <!-- LIST -->
              <section
                aria-label="Daftar revisi"
                class="min-h-0 max-h-[38vh] md:max-h-none md:h-full overflow-y-auto overscroll-contain border-b md:border-b-0 md:border-r border-white/60 bg-white/30 p-3 space-y-2"
              >
                <div class="flex items-center justify-between gap-2 px-1 pb-1">
                  <h3 class="text-[10px] font-bold uppercase tracking-widest text-text-secondary">
                    Versi
                  </h3>
                  <span class="text-[10px] font-semibold text-text-secondary tabular-nums">
                    {{ store.pagination.total }} revisi
                  </span>
                </div>

                <!-- List loading -->
                <div v-if="store.isLoadingList" role="status" class="py-10 text-center">
                  <div class="inline-block w-6 h-6 rounded-full border-2 border-primary border-t-transparent animate-spin" aria-hidden="true"></div>
                  <p class="text-[11px] text-text-secondary mt-2">Memuat riwayat…</p>
                </div>

                <!-- List error -->
                <div v-else-if="store.listError" role="alert" class="rounded-xl border border-error/20 bg-error/10 p-3 text-[11px] text-error">
                  <p class="font-bold">Riwayat gagal dimuat.</p>
                  <p class="mt-0.5">{{ store.listError }}</p>
                  <button
                    type="button"
                    class="mt-2 px-3 py-1.5 rounded-lg bg-error text-white text-[10px] font-bold hover:opacity-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-error/40"
                    @click="retryList"
                  >
                    Coba lagi
                  </button>
                </div>

                <!-- Empty -->
                <div v-else-if="!store.hasRevisions" class="rounded-xl border border-dashed border-custom-border/80 bg-white/30 px-4 py-8 text-center">
                  <p class="text-xs font-bold">Belum ada revisi</p>
                  <p class="text-[10px] text-text-secondary mt-1">
                    Revisi tercatat setiap kali resep disimpan, disalin, atau dikosongkan.
                  </p>
                </div>

                <!-- Rows -->
                <ul v-else class="space-y-1.5">
                  <li v-for="revision in store.revisions" :key="revision.id">
                    <button
                      type="button"
                      class="w-full text-left rounded-xl border p-3 transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
                      :class="
                        revision.id === store.selectedRevisionId
                          ? 'border-primary/40 bg-primary/5'
                          : 'border-white/70 bg-white/40 hover:bg-white/70'
                      "
                      :aria-current="revision.id === store.selectedRevisionId ? 'true' : undefined"
                      @click="selectRevision(revision.id)"
                    >
                      <span class="flex flex-wrap items-center gap-1.5">
                        <span class="font-mono text-xs font-bold">v{{ revision.version }}</span>
                        <StatusBadge
                          :label="REVISION_CHANGE_LABELS[revision.change_type]"
                          :tone="REVISION_CHANGE_TONES[revision.change_type]"
                        />
                      </span>

                      <span class="mt-1 block text-[10px] text-text-secondary">
                        {{ formatDateTime(revision.created_at) }} · {{ actorLabel(revision) }}
                      </span>

                      <span v-if="revision.change_type === 'copy' && revision.source_version !== null" class="mt-1 block text-[10px] text-text-secondary">
                        Disalin dari v{{ revision.source_version }}
                      </span>

                      <span v-if="revision.reason" class="mt-1 block text-[11px] leading-snug line-clamp-2">
                        {{ revision.reason }}
                      </span>
                    </button>
                  </li>
                </ul>

                <!-- Pagination -->
                <div v-if="!store.isLoadingList && store.pagination.last_page > 1" class="flex items-center justify-between gap-2 pt-1">
                  <button
                    type="button"
                    class="px-3 py-1.5 rounded-lg border border-custom-border bg-white/50 text-[10px] font-bold disabled:opacity-40 disabled:cursor-not-allowed hover:bg-white focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
                    :disabled="!store.canGoPrevious"
                    @click="goToPage(store.pagination.current_page - 1)"
                  >
                    Sebelumnya
                  </button>
                  <span class="text-[10px] text-text-secondary tabular-nums">
                    {{ store.pagination.current_page }}/{{ store.pagination.last_page }}
                  </span>
                  <button
                    type="button"
                    class="px-3 py-1.5 rounded-lg border border-custom-border bg-white/50 text-[10px] font-bold disabled:opacity-40 disabled:cursor-not-allowed hover:bg-white focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
                    :disabled="!store.canGoNext"
                    @click="goToPage(store.pagination.current_page + 1)"
                  >
                    Berikutnya
                  </button>
                </div>
              </section>

              <!-- DETAIL -->
              <section aria-label="Detail revisi" class="min-h-0 overflow-y-auto overscroll-contain p-4 sm:p-5 space-y-5">
                <!-- Detail loading -->
                <div v-if="store.isLoadingDetail" role="status" class="py-16 text-center">
                  <div class="inline-block w-7 h-7 rounded-full border-2 border-primary border-t-transparent animate-spin" aria-hidden="true"></div>
                  <p class="text-xs text-text-secondary mt-3">Memuat detail revisi…</p>
                </div>

                <!-- Detail error -->
                <div v-else-if="store.detailError" role="alert" class="rounded-2xl border border-error/20 bg-error/10 p-4 text-xs text-error">
                  <p class="font-bold">Detail revisi gagal dimuat.</p>
                  <p class="mt-0.5">{{ store.detailError }}</p>
                  <button
                    type="button"
                    class="mt-2 px-3 py-1.5 rounded-lg bg-error text-white text-[10px] font-bold hover:opacity-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-error/40"
                    @click="retryDetail"
                  >
                    Coba lagi
                  </button>
                </div>

                <!-- Detail -->
                <template v-else-if="store.detail">
                  <!-- Metadata -->
                  <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="min-w-0">
                      <p class="text-sm font-bold flex flex-wrap items-center gap-2">
                        <span class="font-mono">v{{ store.detail.version }}</span>
                        <StatusBadge
                          :label="REVISION_CHANGE_LABELS[store.detail.change_type]"
                          :tone="REVISION_CHANGE_TONES[store.detail.change_type]"
                        />
                      </p>
                      <p class="mt-1 text-[11px] text-text-secondary">
                        {{ formatDateTime(store.detail.created_at) }} · oleh {{ actorLabel(store.detail) }}
                      </p>
                    </div>

                    <p
                      v-if="store.detail.source_version !== null"
                      class="px-2.5 py-1 rounded-full bg-warning/10 border border-warning/20 text-[10px] font-bold text-warning"
                    >
                      Sumber v{{ store.detail.source_version }}
                    </p>
                  </div>

                  <div v-if="store.detail.reason" class="rounded-xl border border-white/70 bg-white/40 p-3">
                    <p class="text-[10px] font-bold uppercase tracking-widest text-text-secondary">Catatan revisi</p>
                    <p class="mt-1 text-xs leading-relaxed">{{ store.detail.reason }}</p>
                  </div>
                  <p v-else class="text-[11px] text-text-secondary">Tanpa catatan alasan.</p>

                  <!-- Diff -->
                  <div>
                    <h3 class="text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
                      Perubahan komposisi
                    </h3>

                    <p
                      v-if="!hasDiff"
                      class="rounded-xl border border-dashed border-custom-border/80 bg-white/30 px-4 py-6 text-center text-xs text-text-secondary"
                    >
                      Tidak ada perubahan komposisi pada versi ini (revisi pertama atau komposisi sama).
                    </p>

                    <div v-else class="space-y-2">
                      <section
                        v-for="group in diffGroups"
                        :key="group.key"
                        class="rounded-xl border p-3"
                        :class="GROUP_CLASSES[group.key]"
                        :aria-label="`Bahan ${group.label.toLowerCase()}`"
                      >
                        <h4 class="flex items-center gap-1.5 text-[11px] font-bold" :class="GROUP_HEADING_CLASSES[group.key]">
                          <span aria-hidden="true" class="font-mono">{{ group.symbol }}</span>
                          {{ group.label }}
                          <span class="font-semibold text-text-secondary">({{ group.lines.length }})</span>
                        </h4>

                        <ul class="mt-2 space-y-1.5">
                          <li
                            v-for="(line, index) in group.lines"
                            :key="`${group.key}-${line.raw_material_id}-${index}`"
                            class="flex flex-wrap items-center gap-x-2 gap-y-1 rounded-lg bg-white/60 px-2.5 py-2 text-[11px]"
                          >
                            <span
                              class="inline-flex items-center rounded-full border px-1.5 py-0.5 text-[9px] font-bold"
                              :class="GROUP_CHIP_CLASSES[group.key]"
                            >
                              {{ group.label }}
                            </span>

                            <span class="font-semibold break-words">{{ materialLabel(line.raw_material_id) }}</span>

                            <template v-if="isChangedLine(line)">
                              <span class="text-text-secondary">
                                dari {{ formatQtyDisplay(line.previous_net_qty) }} {{ unitLabel(line.previous_unit_id) }}
                              </span>
                              <span aria-hidden="true" class="text-text-secondary">→</span>
                              <span class="font-semibold tabular-nums">
                                menjadi {{ formatQtyDisplay(line.net_qty) }} {{ unitLabel(line.unit_id) }}
                              </span>
                            </template>
                            <span v-else class="tabular-nums text-text-secondary">
                              {{ formatQtyDisplay(line.net_qty) }} {{ unitLabel(line.unit_id) }}
                            </span>
                          </li>
                        </ul>
                      </section>
                    </div>
                  </div>

                  <!-- Snapshot -->
                  <div>
                    <h3 class="text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
                      Snapshot komposisi ({{ snapshot.length }} baris)
                    </h3>

                    <p
                      v-if="snapshot.length === 0"
                      class="rounded-xl border border-dashed border-custom-border/80 bg-white/30 px-4 py-6 text-center text-xs text-text-secondary"
                    >
                      Snapshot kosong: resep tidak punya bahan pada versi ini.
                    </p>

                    <div v-else class="overflow-x-auto rounded-xl border border-white/70 bg-white/50">
                      <table class="w-full min-w-[560px] text-left text-[11px]">
                        <caption class="sr-only">
                          Komposisi bahan yang tersimpan pada revisi ini
                        </caption>
                        <thead>
                          <tr class="border-b border-white/70 text-[9px] uppercase tracking-wider text-text-secondary">
                            <th scope="col" class="px-2.5 py-2 font-bold">Bahan</th>
                            <th scope="col" class="px-2.5 py-2 font-bold">Jumlah</th>
                            <th scope="col" class="px-2.5 py-2 font-bold">Yield</th>
                            <th scope="col" class="px-2.5 py-2 font-bold">Netto basis</th>
                            <th scope="col" class="px-2.5 py-2 font-bold">Bruto basis</th>
                          </tr>
                        </thead>
                        <tbody>
                          <tr
                            v-for="(item, index) in snapshot"
                            :key="`${item.raw_material_id}-${index}`"
                            class="border-b border-white/50 last:border-0"
                          >
                            <td class="px-2.5 py-2 font-semibold break-words">{{ materialLabel(item.raw_material_id) }}</td>
                            <td class="px-2.5 py-2 tabular-nums">
                              {{ formatQtyDisplay(item.net_qty) }} {{ unitLabel(item.unit_id) }}
                            </td>
                            <td class="px-2.5 py-2 tabular-nums">{{ formatPercentDisplay(item.yield_percent) }}</td>
                            <td class="px-2.5 py-2 tabular-nums">{{ formatQtyDisplay(item.net_qty_base) }}</td>
                            <td class="px-2.5 py-2 tabular-nums">{{ formatQtyDisplay(item.gross_qty_base) }}</td>
                          </tr>
                        </tbody>
                      </table>
                    </div>
                  </div>
                </template>

                <!-- Nothing selected yet -->
                <div v-else class="py-16 text-center">
                  <p class="text-sm font-bold">Pilih satu revisi</p>
                  <p class="text-xs text-text-secondary mt-1">
                    Detail snapshot dan perubahannya tampil di sini.
                  </p>
                </div>
              </section>
            </div>
          </aside>
        </Transition>
      </div>
    </Transition>
  </Teleport>
</template>
