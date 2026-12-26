<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { storeToRefs } from 'pinia';
import ReportDateRangePicker from '@/features/reports/components/ReportDateRangePicker.vue';
import TrendChart from '@/features/reports/components/TrendChart.vue';
import MovementDetailModal from '@/features/inventory/movements/components/MovementDetailModal.vue';
import { useInventoryReportStore } from '@/features/reports/stores/inventoryReportStore';
import { useRawMaterialStore } from '@/features/inventory/materials/stores/rawMaterialStore';
import { useCategoryOptions } from '@/features/inventory/categories/composables/useCategoryOptions';
import { formatPercent, formatReportMoney } from '@/features/reports/utils/format';
import { formatApiNumber, parseApiDecimal } from '@/features/inventory/shared/utils/inventoryNumber';
import {
  getMovementTypeMeta,
  MOVEMENT_TYPE_FILTER_GROUPS,
} from '@/features/inventory/movements/utils/movementTypeMeta';
import type {
  InventoryAdjustmentDirection,
  InventoryAdjustmentRow,
  InventoryReportExportType,
  InventoryReportFilters,
  InventoryReportTab,
  InventoryStockCardMaterial,
  InventoryStockCardRow,
  InventorySummaryRow,
  InventoryVarianceSort,
  ReportFilters,
} from '@shared/types/report';
import type { UserRole } from '@shared/types/auth';
import type {
  MovementType,
  RawMaterial,
  StockMovement,
} from '@/features/inventory/types/inventory';

const PER_PAGE = 15;

const props = defineProps<{
  activeTab: InventoryReportTab;
  rawMaterialId: number | null;
  role: UserRole | null;
}>();

const emit = defineEmits<{
  (e: 'open-stock-card', materialId: number): void;
  (e: 'update:raw-material-id', materialId: number | null): void;
}>();

const reportStore = useInventoryReportStore();
const rawMaterialStore = useRawMaterialStore();
const { options: categoryOptions, load: loadCategoryOptions } = useCategoryOptions();
const { summary, adjustments, waste, variance, stockCard, isLoading, isExporting, errorMessage } =
  storeToRefs(reportStore);

const range = ref<ReportFilters>({ preset: 'today' });
const categoryId = ref<number | ''>('');
const search = ref('');
const onlyWithMovements = ref(false);
const adjustmentMaterialId = ref<number | ''>('');
const direction = ref<InventoryAdjustmentDirection>('all');
const includeReversed = ref(true);
const anchorOnly = ref(false);
const varianceSort = ref<InventoryVarianceSort>('name_asc');
const stockCardMaterialId = ref<number | ''>(props.rawMaterialId ?? '');
const stockCardMovementType = ref<MovementType | ''>('');
const page = ref(1);

const detailOpen = ref(false);
const detailMovement = ref<StockMovement | null>(null);

const canViewFinancials = computed(
  () => props.role === 'admin' || props.role === 'manager',
);

const materialOptions = computed(() =>
  rawMaterialStore.materials.map((material) => ({
    value: material.id,
    label: `${material.name} — ${material.sku}`,
    name: material.name,
    sku: material.sku,
  })),
);

const summaryTotals = computed(() => summary.value?.totals ?? summary.value?.summary ?? null);
const adjustmentTotals = computed(
  () => adjustments.value?.totals ?? adjustments.value?.summary ?? null,
);
const wasteKpis = computed(() => waste.value?.kpis ?? waste.value?.summary ?? null);
const wasteDrivers = computed(
  () => waste.value?.top_waste_drivers ?? waste.value?.top_drivers ?? [],
);
const wasteReasons = computed(
  () => waste.value?.by_reason ?? waste.value?.reason_breakdown ?? [],
);

const wasteTrendPoints = computed(() =>
  (waste.value?.trend ?? []).map((point) => ({
    bucket: point.date,
    label: point.label,
    net_waste_qty: point.net_waste_qty,
    grand_total: null,
  })),
);

const selectedStockCardMaterial = computed<number | ''>({
  get: () => stockCardMaterialId.value,
  set: (value) => {
    stockCardMaterialId.value = value;
    emit('update:raw-material-id', value === '' ? null : value);
  },
});

const canExport = computed(
  () => props.activeTab !== 'kartu-stok' || stockCardMaterialId.value !== '',
);

const stockUnit = computed(() => stockCard.value?.material.base_unit_code ?? '');
const stockMaterialName = computed(() => {
  const material = stockCard.value?.material;
  if (!material) return '';
  return `${material.name} — ${material.sku}`;
});

const currentMeta = computed(() => {
  if (props.activeTab === 'ringkasan') return summary.value?.meta ?? null;
  if (props.activeTab === 'opname') return adjustments.value?.meta ?? null;
  if (props.activeTab === 'variance') return variance.value?.meta ?? null;
  if (props.activeTab === 'waste') return waste.value?.meta ?? null;
  return stockCard.value?.meta ?? null;
});

const displayMoney = (value: string | null | undefined): string =>
  value === null || value === undefined ? '—' : formatReportMoney(value);

const displayPercent = (value: string | null | undefined): string =>
  value === null || value === undefined ? '—' : formatPercent(value);

const displayQty = (
  value: string | number | null | undefined,
  unit?: string | null,
): string => {
  const formatted = formatApiNumber(value, 4);
  return unit ? `${formatted} ${unit}` : formatted;
};

const moneyTitle = (value: string | null | undefined): string =>
  value === null || value === undefined ? 'Belum bernilai' : '';

const movementMeta = (type: string) => getMovementTypeMeta(type as MovementType);

const formatLocalTime = (value: string | null | undefined): string => {
  if (!value) return '—';
  const parsed = new Date(value);
  if (Number.isNaN(parsed.getTime())) return value;
  return parsed.toLocaleString('id-ID', {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  });
};

const rangeParams = (): InventoryReportFilters => ({ ...range.value });

const baseFilterParams = (): InventoryReportFilters => ({
  ...rangeParams(),
  ...(categoryId.value === '' ? {} : { category_id: categoryId.value }),
  ...(search.value.trim() === '' ? {} : { search: search.value.trim() }),
});

const paramsForActiveTab = (withPagination: boolean): InventoryReportFilters => {
  const base = baseFilterParams();
  const paging = withPagination ? { page: page.value, per_page: PER_PAGE } : {};

  if (props.activeTab === 'ringkasan') {
    return {
      ...base,
      ...(onlyWithMovements.value ? { only_with_movements: true } : {}),
      ...paging,
    };
  }

  if (props.activeTab === 'opname') {
    return {
      ...base,
      ...(adjustmentMaterialId.value === '' ? {} : { raw_material_id: adjustmentMaterialId.value }),
      direction: direction.value,
      include_reversed: includeReversed.value,
      ...paging,
    };
  }

  if (props.activeTab === 'waste') {
    return { ...base, ...paging };
  }

  if (props.activeTab === 'variance') {
    return {
      ...base,
      ...(anchorOnly.value ? { anchor_only: true } : {}),
      sort: varianceSort.value,
      ...paging,
    };
  }

  return {
    ...rangeParams(),
    ...(stockCardMaterialId.value === '' ? {} : { raw_material_id: stockCardMaterialId.value }),
    ...(stockCardMovementType.value === '' ? {} : { movement_type: stockCardMovementType.value }),
    ...paging,
  };
};

const loadActive = async (): Promise<void> => {
  if (props.activeTab === 'ringkasan') {
    await reportStore.loadSummary(paramsForActiveTab(true));
    return;
  }

  if (props.activeTab === 'opname') {
    await reportStore.loadAdjustments(paramsForActiveTab(true));
    return;
  }

  if (props.activeTab === 'waste') {
    await reportStore.loadWaste(paramsForActiveTab(true));
    return;
  }

  if (props.activeTab === 'variance') {
    await reportStore.loadVariance(paramsForActiveTab(true));
    return;
  }

  if (stockCardMaterialId.value === '') {
    reportStore.resetStockCard();
    return;
  }

  await reportStore.loadStockCard(paramsForActiveTab(true));
};

const exportTypeByTab: Record<InventoryReportTab, InventoryReportExportType> = {
  ringkasan: 'summary',
  opname: 'adjustments',
  variance: 'variance',
  waste: 'waste',
  'kartu-stok': 'stock-card',
};

const exportCurrent = async (): Promise<void> => {
  if (!canExport.value) return;
  await reportStore.exportCsv(exportTypeByTab[props.activeTab], paramsForActiveTab(false));
};

const onRangeChange = (next: ReportFilters): void => {
  range.value = { ...next };
  page.value = 1;
  void loadActive();
};

const applyFilters = (): void => {
  page.value = 1;
  void loadActive();
};

const goToStockCard = (materialId: number): void => {
  emit('open-stock-card', materialId);
};

const changePage = (nextPage: number): void => {
  const meta = currentMeta.value;
  if (!meta || nextPage < 1 || nextPage > meta.last_page) return;
  page.value = nextPage;
  void loadActive();
};

const toStockMovement = (
  row: InventoryStockCardRow,
  material: InventoryStockCardMaterial,
): StockMovement => {
  const rawMaterial: RawMaterial = {
    id: row.raw_material_id,
    category_id: row.category_id ?? material.category_id ?? 0,
    sku: row.sku || material.sku,
    name: row.material_name || material.name,
    unit: material.base_unit_code ?? '',
    base_unit_id: null,
    current_stock: parseApiDecimal(row.balance_after) ?? 0,
    minimum_stock: 0,
    is_active: true,
    is_low_stock: false,
    category:
      row.category_id !== null
        ? {
            id: row.category_id,
            name: row.category_name ?? '',
            description: null,
            created_at: null,
            updated_at: null,
          }
        : undefined,
    created_at: null,
    updated_at: null,
  };

  const movement: StockMovement = {
    id: row.id,
    raw_material_id: row.raw_material_id,
    user_id: row.user_id ?? '',
    movement_type: row.movement_type as MovementType,
    quantity: parseApiDecimal(row.qty_delta) ?? 0,
    balance_before: parseApiDecimal(row.balance_before) ?? 0,
    balance_after: parseApiDecimal(row.balance_after) ?? 0,
    qty_delta: row.qty_delta,
    reason: row.reason,
    reference_id: row.reference_id,
    reference_movement_id: row.reference_movement_id,
    is_reversal: row.is_reversal,
    reversed_by_movement_id: row.reversed_by_movement_id,
    created_at: row.created_at,
    created_at_human: row.created_at_local,
    raw_material: rawMaterial,
    user: row.user ?? undefined,
  };

  if (row.unit_cost_snapshot !== undefined) movement.unit_cost_snapshot = row.unit_cost_snapshot;
  if (row.gross_total_cost !== undefined) movement.gross_total_cost = row.gross_total_cost;
  if (row.discount_amount !== undefined) movement.discount_amount = row.discount_amount;
  if (row.allocated_extra_cost !== undefined) movement.allocated_extra_cost = row.allocated_extra_cost;
  if (row.net_total_cost !== undefined) movement.net_total_cost = row.net_total_cost;
  if (row.wac_before !== undefined) movement.wac_before = row.wac_before;
  if (row.wac_after !== undefined) movement.wac_after = row.wac_after;
  if (row.value_before !== undefined) movement.value_before = row.value_before;
  if (row.value_delta !== undefined) movement.value_delta = row.value_delta;
  if (row.value_after !== undefined) movement.value_after = row.value_after;
  if (row.cost_source !== undefined) movement.cost_source = row.cost_source;
  if (row.cost_input_mode === 'total' || row.cost_input_mode === 'per_unit') {
    movement.cost_input_mode = row.cost_input_mode;
  }

  return movement;
};

const openStockCardRow = (row: InventoryStockCardRow): void => {
  if (!stockCard.value) return;
  detailMovement.value = toStockMovement(row, stockCard.value.material);
  detailOpen.value = true;
};

const summaryRowClick = (row: InventorySummaryRow): void => {
  goToStockCard(row.raw_material_id);
};

const adjustmentBadgeClass = (row: InventoryAdjustmentRow): string => {
  if (row.direction === 'surplus') return 'bg-success/10 text-success';
  if (row.direction === 'deficit') return 'bg-error/10 text-error';
  return 'bg-text-disabled/10 text-text-secondary';
};

const adjustmentBadgeLabel = (row: InventoryAdjustmentRow): string => {
  if (row.direction === 'surplus') return 'Surplus';
  if (row.direction === 'deficit') return 'Deficit';
  return 'Netral';
};

watch(
  () => [props.activeTab, props.rawMaterialId] as const,
  ([tab, materialId]) => {
    stockCardMaterialId.value = materialId ?? '';
    page.value = 1;

    if (tab === 'kartu-stok' && (materialId === null || materialId === undefined)) {
      reportStore.resetStockCard();
      return;
    }

    void loadActive();
  },
);

onMounted(() => {
  void loadCategoryOptions();
  if (rawMaterialStore.materials.length === 0) {
    void rawMaterialStore.fetchMaterials({ is_active: true, per_page: 100, page: 1 });
  }
  void loadActive();
});
</script>

<template>
  <div class="flex flex-col gap-5">
    <div class="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-white/60 bg-white/40 p-4">
      <ReportDateRangePicker :filters="range" :is-loading="isLoading" @change="onRangeChange" />
      <button
        type="button"
        data-testid="inventory-export-csv"
        class="rounded-xl border border-custom-border bg-surface px-4 py-2 text-xs font-bold text-text-primary hover:bg-white/70 disabled:cursor-not-allowed disabled:opacity-40"
        :disabled="!canExport || isExporting"
        @click="exportCurrent"
      >
        {{ isExporting ? 'Mengekspor...' : 'Ekspor CSV' }}
      </button>
    </div>

    <div
      v-if="errorMessage"
      role="alert"
      data-testid="inventory-report-error"
      class="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-error/30 bg-error/5 p-4 text-xs font-semibold text-error"
    >
      <span>{{ errorMessage }}</span>
      <button
        type="button"
        class="rounded-xl border border-error/30 bg-surface px-3 py-1.5 text-[11px] font-bold text-error hover:bg-error/10"
        @click="applyFilters"
      >
        Coba Lagi
      </button>
    </div>

    <p v-if="isLoading" class="py-8 text-center text-xs text-text-secondary" role="status">
      Memuat laporan inventory...
    </p>

    <!-- ========================================== -->
    <!-- RINGKASAN MUTASI                           -->
    <!-- ========================================== -->
    <template v-if="props.activeTab === 'ringkasan'">
      <section class="flex flex-wrap items-end gap-3 rounded-2xl border border-white/60 bg-white/40 p-4">
        <label class="text-[11px]">
          <span class="font-semibold text-text-secondary">Kategori</span>
          <select
            v-model="categoryId"
            aria-label="Filter kategori ringkasan"
            class="mt-1 block rounded-xl border border-custom-border bg-surface px-3 py-1.5"
          >
            <option value="">Semua kategori</option>
            <option v-for="option in categoryOptions" :key="option.value" :value="option.value">
              {{ option.label }}
            </option>
          </select>
        </label>
        <label class="min-w-48 flex-1 text-[11px]">
          <span class="font-semibold text-text-secondary">Cari bahan</span>
          <input
            v-model="search"
            aria-label="Cari bahan ringkasan"
            class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-1.5"
            placeholder="Nama atau SKU bahan"
            @keyup.enter="applyFilters"
          />
        </label>
        <label class="flex items-center gap-2 pb-1.5 text-[11px] font-semibold text-text-secondary">
          <input v-model="onlyWithMovements" type="checkbox" @change="applyFilters" />
          Hanya bahan bermutasi
        </label>
        <button
          type="button"
          class="rounded-xl bg-primary px-4 py-2 text-[11px] font-bold text-surface"
          @click="applyFilters"
        >
          Terapkan
        </button>
      </section>

      <template v-if="summary && summaryTotals">
        <section class="grid grid-cols-2 gap-3 lg:grid-cols-5">
          <div class="rounded-2xl border border-white/60 bg-white/40 p-4">
            <p class="text-[10px] font-bold uppercase text-text-secondary">Jumlah Bahan</p>
            <p class="mt-1 text-xl font-black tabular-nums">{{ summaryTotals.material_count }}</p>
          </div>
          <div class="rounded-2xl border border-white/60 bg-white/40 p-4">
            <p class="text-[10px] font-bold uppercase text-text-secondary">Jumlah Mutasi</p>
            <p class="mt-1 text-xl font-black tabular-nums">{{ summaryTotals.movement_count }}</p>
          </div>
          <div v-if="canViewFinancials" class="rounded-2xl border border-white/60 bg-white/40 p-4">
            <p class="text-[10px] font-bold uppercase text-text-secondary">Nilai Awal</p>
            <p class="mt-1 text-lg font-black tabular-nums" :title="moneyTitle(summaryTotals.opening_value)">
              {{ displayMoney(summaryTotals.opening_value) }}
            </p>
          </div>
          <div v-if="canViewFinancials" class="rounded-2xl border border-white/60 bg-white/40 p-4">
            <p class="text-[10px] font-bold uppercase text-text-secondary">Selisih Nilai</p>
            <p class="mt-1 text-lg font-black tabular-nums" :title="moneyTitle(summaryTotals.value_delta)">
              {{ displayMoney(summaryTotals.value_delta) }}
            </p>
          </div>
          <div v-if="canViewFinancials" class="rounded-2xl border border-white/60 bg-white/40 p-4">
            <p class="text-[10px] font-bold uppercase text-text-secondary">Nilai Akhir</p>
            <p class="mt-1 text-lg font-black tabular-nums" :title="moneyTitle(summaryTotals.closing_value)">
              {{ displayMoney(summaryTotals.closing_value) }}
            </p>
          </div>
        </section>

        <div
          v-if="canViewFinancials && summaryTotals.has_legacy_unvalued"
          data-testid="legacy-unvalued-banner"
          class="rounded-2xl border border-warning/30 bg-warning/10 p-3 text-xs font-medium text-warning"
        >
          Sebanyak {{ summaryTotals.unvalued_movements_count ?? 0 }} mutasi historis belum memiliki
          snapshot biaya dan tidak dimasukkan ke total Rp.
        </div>

        <p class="text-[10px] text-text-secondary">
          Kuantitas total lintas bahan merupakan penjumlahan lintas satuan dasar
          (contoh: kg + L + pcs). Gunakan kolom per bahan untuk angka yang setara.
        </p>

        <section class="overflow-x-auto rounded-2xl border border-white/60 bg-white/40">
          <table class="w-full min-w-[1050px] text-left text-[11px]">
            <thead class="border-b border-custom-border bg-background/60 text-[9px] uppercase text-text-secondary">
              <tr>
                <th class="px-4 py-2">Bahan</th>
                <th class="px-4 py-2 text-right">Opening</th>
                <th class="px-4 py-2 text-right">Masuk</th>
                <th class="px-4 py-2 text-right">Penjualan</th>
                <th class="px-4 py-2 text-right">Waste</th>
                <th class="px-4 py-2 text-right">Keluar Manual</th>
                <th class="px-4 py-2 text-right">Penyesuaian</th>
                <th class="px-4 py-2 text-right">Reversal / Koreksi</th>
                <th class="px-4 py-2 text-right">Net</th>
                <th class="px-4 py-2 text-right">Closing</th>
                <th v-if="canViewFinancials" class="px-4 py-2 text-right">Nilai Awal</th>
                <th v-if="canViewFinancials" class="px-4 py-2 text-right">Selisih Nilai</th>
                <th v-if="canViewFinancials" class="px-4 py-2 text-right">Nilai Akhir</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="row in summary.data"
                :key="row.raw_material_id"
                data-testid="summary-row"
                class="cursor-pointer border-b border-custom-border/40 transition last:border-0 hover:bg-white/50"
                @click="summaryRowClick(row)"
              >
                <td class="px-4 py-2">
                  <button
                    type="button"
                    class="text-left font-semibold text-primary hover:underline"
                    @click.stop="summaryRowClick(row)"
                  >
                    {{ row.name }}
                  </button>
                  <p class="text-[9px] text-text-secondary">
                    {{ row.sku }} · {{ row.category_name ?? 'Tanpa kategori' }}
                  </p>
                </td>
                <td class="px-4 py-2 text-right tabular-nums">{{ displayQty(row.opening_qty, row.base_unit_code) }}</td>
                <td class="px-4 py-2 text-right tabular-nums">{{ displayQty(row.inbound_qty) }}</td>
                <td class="px-4 py-2 text-right tabular-nums">{{ displayQty(row.sale_out_qty) }}</td>
                <td class="px-4 py-2 text-right tabular-nums">{{ displayQty(row.waste_out_qty) }}</td>
                <td class="px-4 py-2 text-right tabular-nums">{{ displayQty(row.manual_out_qty) }}</td>
                <td class="px-4 py-2 text-right tabular-nums">{{ displayQty(row.adjustment_qty) }}</td>
                <td class="px-4 py-2 text-right tabular-nums">{{ displayQty(row.reversal_qty) }}</td>
                <td class="px-4 py-2 text-right font-semibold tabular-nums">{{ displayQty(row.net_change_qty) }}</td>
                <td class="px-4 py-2 text-right font-bold tabular-nums">{{ displayQty(row.closing_qty, row.base_unit_code) }}</td>
                <td v-if="canViewFinancials" class="px-4 py-2 text-right tabular-nums" :title="moneyTitle(row.opening_value)">
                  {{ displayMoney(row.opening_value) }}
                </td>
                <td v-if="canViewFinancials" class="px-4 py-2 text-right tabular-nums" :title="moneyTitle(row.value_delta)">
                  {{ displayMoney(row.value_delta) }}
                </td>
                <td v-if="canViewFinancials" class="px-4 py-2 text-right tabular-nums" :title="moneyTitle(row.closing_value)">
                  {{ displayMoney(row.closing_value) }}
                </td>
              </tr>
            </tbody>
          </table>
          <p v-if="summary.data.length === 0" class="p-8 text-center text-xs text-text-secondary">
            Tidak ada bahan pada filter ini.
          </p>
        </section>

        <div class="flex items-center justify-between text-[11px] text-text-secondary">
          <span>Halaman {{ summary.meta.current_page }} dari {{ summary.meta.last_page }} · {{ summary.meta.total }} bahan</span>
          <div class="flex gap-2">
            <button
              type="button"
              class="rounded-lg border border-custom-border px-3 py-1.5 disabled:opacity-40"
              :disabled="summary.meta.current_page <= 1"
              @click="changePage(summary.meta.current_page - 1)"
            >
              Sebelumnya
            </button>
            <button
              type="button"
              class="rounded-lg border border-custom-border px-3 py-1.5 disabled:opacity-40"
              :disabled="summary.meta.current_page >= summary.meta.last_page"
              @click="changePage(summary.meta.current_page + 1)"
            >
              Berikutnya
            </button>
          </div>
        </div>
      </template>
    </template>

    <!-- ========================================== -->
    <!-- OPNAME & PENYESUAIAN                       -->
    <!-- ========================================== -->
    <template v-else-if="props.activeTab === 'opname'">
      <section class="flex flex-wrap items-end gap-3 rounded-2xl border border-white/60 bg-white/40 p-4">
        <label class="text-[11px]">
          <span class="font-semibold text-text-secondary">Kategori</span>
          <select
            v-model="categoryId"
            aria-label="Filter kategori opname"
            class="mt-1 block rounded-xl border border-custom-border bg-surface px-3 py-1.5"
          >
            <option value="">Semua kategori</option>
            <option v-for="option in categoryOptions" :key="option.value" :value="option.value">
              {{ option.label }}
            </option>
          </select>
        </label>
        <label class="min-w-44 text-[11px]">
          <span class="font-semibold text-text-secondary">Bahan</span>
          <select
            v-model="adjustmentMaterialId"
            aria-label="Filter bahan opname"
            class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-1.5"
          >
            <option value="">Semua bahan</option>
            <option v-for="option in materialOptions" :key="option.value" :value="option.value">
              {{ option.label }}
            </option>
          </select>
        </label>
        <label class="text-[11px]">
          <span class="font-semibold text-text-secondary">Arah</span>
          <select
            v-model="direction"
            aria-label="Filter arah selisih"
            class="mt-1 block rounded-xl border border-custom-border bg-surface px-3 py-1.5"
          >
            <option value="all">Semua</option>
            <option value="surplus">Surplus</option>
            <option value="deficit">Deficit</option>
          </select>
        </label>
        <label class="flex items-center gap-2 pb-1.5 text-[11px] font-semibold text-text-secondary">
          <input v-model="includeReversed" type="checkbox" @change="applyFilters" />
          Tampilkan yang sudah dikoreksi
        </label>
        <button
          type="button"
          class="rounded-xl bg-primary px-4 py-2 text-[11px] font-bold text-surface"
          @click="applyFilters"
        >
          Terapkan
        </button>
      </section>

      <p class="rounded-2xl border border-info/20 bg-info/5 p-3 text-[11px] text-info">
        Data disajikan per mutasi <strong>ADJUSTMENT</strong> / <strong>MANUAL_ADJUST</strong>.
        <router-link to="/inventory/opnames" class="ml-1 font-bold underline">
          Buka sesi Stock Opname
        </router-link>
        untuk menghitung fisik dan posting penyesuaian.
      </p>

      <template v-if="adjustments && adjustmentTotals">
        <section class="grid grid-cols-2 gap-3 lg:grid-cols-5">
          <div class="rounded-2xl border border-white/60 bg-white/40 p-4">
            <p class="text-[10px] font-bold uppercase text-text-secondary">Mutasi Penyesuaian</p>
            <p class="mt-1 text-xl font-black tabular-nums">{{ adjustmentTotals.adjustment_count }}</p>
          </div>
          <div class="rounded-2xl border border-white/60 bg-white/40 p-4">
            <p class="text-[10px] font-bold uppercase text-text-secondary">Surplus / Deficit</p>
            <p class="mt-1 text-xl font-black tabular-nums">
              <span class="text-success">{{ adjustmentTotals.surplus_count }}</span>
              <span class="text-text-secondary"> / </span>
              <span class="text-error">{{ adjustmentTotals.deficit_count }}</span>
            </p>
          </div>
          <div class="rounded-2xl border border-white/60 bg-white/40 p-4">
            <p class="text-[10px] font-bold uppercase text-text-secondary">Net Selisih Qty</p>
            <p class="mt-1 text-xl font-black tabular-nums">{{ displayQty(adjustmentTotals.net_variance_qty) }}</p>
          </div>
          <div v-if="canViewFinancials" class="rounded-2xl border border-white/60 bg-white/40 p-4">
            <p class="text-[10px] font-bold uppercase text-text-secondary">Selisih Nilai</p>
            <p class="mt-1 text-lg font-black tabular-nums" :title="moneyTitle(adjustmentTotals.value_delta)">
              {{ displayMoney(adjustmentTotals.value_delta) }}
            </p>
          </div>
        </section>

        <div
          v-if="canViewFinancials && adjustmentTotals.has_legacy_unvalued"
          data-testid="legacy-unvalued-banner"
          class="rounded-2xl border border-warning/30 bg-warning/10 p-3 text-xs font-medium text-warning"
        >
          Sebanyak {{ adjustmentTotals.unvalued_movements_count ?? 0 }} mutasi historis belum memiliki
          snapshot biaya dan tidak dimasukkan ke total Rp.
        </div>

        <section class="overflow-x-auto rounded-2xl border border-white/60 bg-white/40">
          <table class="w-full min-w-[1100px] text-left text-[11px]">
            <thead class="border-b border-custom-border bg-background/60 text-[9px] uppercase text-text-secondary">
              <tr>
                <th class="px-4 py-2">Waktu</th>
                <th class="px-4 py-2">Bahan</th>
                <th class="px-4 py-2">Arah</th>
                <th class="px-4 py-2 text-right">Qty Sistem</th>
                <th class="px-4 py-2 text-right">Qty Aktual</th>
                <th class="px-4 py-2 text-right">Variance</th>
                <th class="px-4 py-2">Alasan</th>
                <th class="px-4 py-2">Referensi</th>
                <th class="px-4 py-2">Aktor / Approver</th>
                <th v-if="canViewFinancials" class="px-4 py-2 text-right">Nilai</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="row in adjustments.data" :key="row.id" class="border-b border-custom-border/40 last:border-0">
                <td class="px-4 py-2 whitespace-nowrap">{{ formatLocalTime(row.created_at_local ?? row.created_at) }}</td>
                <td class="px-4 py-2">
                  <p class="font-semibold">{{ row.material_name }}</p>
                  <p class="text-[9px] text-text-secondary">{{ row.sku }}</p>
                </td>
                <td class="px-4 py-2">
                  <span class="rounded-full px-2 py-0.5 text-[9px] font-bold" :class="adjustmentBadgeClass(row)">
                    {{ adjustmentBadgeLabel(row) }}
                  </span>
                  <span v-if="row.is_reversed" class="ml-1 rounded-full bg-info/10 px-2 py-0.5 text-[9px] font-bold text-info">
                    Dikoreksi
                  </span>
                </td>
                <td class="px-4 py-2 text-right tabular-nums">{{ displayQty(row.qty_system) }}</td>
                <td class="px-4 py-2 text-right tabular-nums">{{ displayQty(row.qty_actual) }}</td>
                <td class="px-4 py-2 text-right font-bold tabular-nums">{{ displayQty(row.variance_qty) }}</td>
                <td class="px-4 py-2">{{ row.reason }}</td>
                <td class="px-4 py-2 font-mono">{{ row.reference_id ?? '—' }}</td>
                <td class="px-4 py-2">
                  <p>{{ row.user_name ?? '—' }}</p>
                  <p v-if="row.approver_name" class="text-[9px] text-text-secondary">
                    Approver: {{ row.approver_name }}
                  </p>
                </td>
                <td v-if="canViewFinancials" class="px-4 py-2 text-right tabular-nums" :title="moneyTitle(row.value_delta)">
                  {{ displayMoney(row.value_delta) }}
                </td>
              </tr>
            </tbody>
          </table>
          <p v-if="adjustments.data.length === 0" class="p-8 text-center text-xs text-text-secondary">
            Tidak ada mutasi penyesuaian pada periode ini.
          </p>
        </section>

        <div class="flex items-center justify-between text-[11px] text-text-secondary">
          <span>Halaman {{ adjustments.meta.current_page }} dari {{ adjustments.meta.last_page }} · {{ adjustments.meta.total }} mutasi</span>
          <div class="flex gap-2">
            <button
              type="button"
              class="rounded-lg border border-custom-border px-3 py-1.5 disabled:opacity-40"
              :disabled="adjustments.meta.current_page <= 1"
              @click="changePage(adjustments.meta.current_page - 1)"
            >
              Sebelumnya
            </button>
            <button
              type="button"
              class="rounded-lg border border-custom-border px-3 py-1.5 disabled:opacity-40"
              :disabled="adjustments.meta.current_page >= adjustments.meta.last_page"
              @click="changePage(adjustments.meta.current_page + 1)"
            >
              Berikutnya
            </button>
          </div>
        </div>
      </template>
    </template>

    <!-- ========================================== -->
    <!-- VARIANSI BOM                               -->
    <!-- ========================================== -->
    <template v-else-if="props.activeTab === 'variance'">
      <section class="flex flex-wrap items-end gap-3 rounded-2xl border border-white/60 bg-white/40 p-4">
        <label class="text-[11px]">
          <span class="font-semibold text-text-secondary">Kategori</span>
          <select
            v-model="categoryId"
            aria-label="Filter kategori variansi"
            class="mt-1 block rounded-xl border border-custom-border bg-surface px-3 py-1.5"
          >
            <option value="">Semua kategori</option>
            <option v-for="option in categoryOptions" :key="option.value" :value="option.value">
              {{ option.label }}
            </option>
          </select>
        </label>
        <label class="min-w-48 flex-1 text-[11px]">
          <span class="font-semibold text-text-secondary">Cari bahan</span>
          <input
            v-model="search"
            aria-label="Cari bahan variansi"
            class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-1.5"
            placeholder="Nama atau SKU bahan"
            @keyup.enter="applyFilters"
          />
        </label>
        <label class="text-[11px]">
          <span class="font-semibold text-text-secondary">Urutkan</span>
          <select
            v-model="varianceSort"
            aria-label="Urutkan variansi"
            class="mt-1 block rounded-xl border border-custom-border bg-surface px-3 py-1.5"
            @change="applyFilters"
          >
            <option value="name_asc">Nama A-Z</option>
            <option value="variance_qty_desc">Variansi terbesar</option>
            <option value="variance_qty_asc">Variansi terkecil</option>
            <option value="actual_desc">Actual usage terbesar</option>
          </select>
        </label>
        <label class="flex items-center gap-2 pb-1.5 text-[11px] font-semibold text-text-secondary">
          <input v-model="anchorOnly" type="checkbox" @change="applyFilters" />
          Hanya yang ter-anchor opname
        </label>
        <button
          type="button"
          class="rounded-xl bg-primary px-4 py-2 text-[11px] font-bold text-surface"
          @click="applyFilters"
        >
          Terapkan
        </button>
      </section>

      <div class="rounded-2xl border border-info/20 bg-info/5 p-3 text-[11px] text-info">
        <p>
          <strong>bom_source = current_recipe</strong> — theoretical usage dihitung dari resep
          aktif saat ini (bukan snapshot historis). Anchor:
          <strong>{{ variance?.anchor_status === 'anchored' ? 'anchored' : 'book_only' }}</strong>
          ({{ variance?.anchor?.posted_opname_count ?? 0 }} opname posted).
        </p>
      </div>

      <template v-if="variance">
        <div
          v-if="canViewFinancials && Boolean(variance.totals.has_legacy_unvalued)"
          data-testid="variance-legacy-unvalued-banner"
          class="rounded-2xl border border-warning/30 bg-warning/10 p-3 text-xs font-medium text-warning"
        >
          Ada mutasi unvalued pada periode ini; nilai Rp yang tidak bernilai ditampilkan
          sebagai “Belum bernilai”, bukan Rp 0.
        </div>

        <section class="overflow-x-auto rounded-2xl border border-white/60 bg-white/40">
          <table class="w-full min-w-[1100px] text-left text-[11px]">
            <thead class="border-b border-custom-border bg-background/60 text-[9px] uppercase text-text-secondary">
              <tr>
                <th class="px-4 py-2">Bahan</th>
                <th class="px-4 py-2 text-right">Theoretical</th>
                <th class="px-4 py-2 text-right">Sale</th>
                <th class="px-4 py-2 text-right">Waste</th>
                <th class="px-4 py-2 text-right">Lain</th>
                <th class="px-4 py-2 text-right">Actual</th>
                <th class="px-4 py-2 text-right">Variansi</th>
                <th class="px-4 py-2 text-right">%</th>
                <th class="px-4 py-2 text-right">Unexplained</th>
                <th v-if="canViewFinancials" class="px-4 py-2 text-right">Nilai Variansi</th>
                <th class="px-4 py-2">Anchor</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="row in variance.data" :key="row.raw_material_id" class="border-b border-custom-border/40 last:border-0">
                <td class="px-4 py-2">
                  <p class="font-semibold">{{ row.name }}</p>
                  <p class="text-[9px] text-text-secondary">{{ row.sku }}</p>
                </td>
                <td class="px-4 py-2 text-right tabular-nums">{{ displayQty(row.theoretical_qty) }}</td>
                <td class="px-4 py-2 text-right tabular-nums">{{ displayQty(row.sale_usage_qty) }}</td>
                <td class="px-4 py-2 text-right tabular-nums">{{ displayQty(row.waste_usage_qty) }}</td>
                <td class="px-4 py-2 text-right tabular-nums">{{ displayQty(row.other_usage_qty) }}</td>
                <td class="px-4 py-2 text-right font-semibold tabular-nums">{{ displayQty(row.actual_usage_qty) }}</td>
                <td class="px-4 py-2 text-right font-bold tabular-nums">{{ displayQty(row.variance_qty) }}</td>
                <td class="px-4 py-2 text-right tabular-nums">{{ displayPercent(row.variance_percent) }}</td>
                <td class="px-4 py-2 text-right tabular-nums">{{ displayQty(row.unexplained_variance_qty) }}</td>
                <td v-if="canViewFinancials" class="px-4 py-2 text-right tabular-nums" :title="moneyTitle(row.variance_value ?? null)">
                  {{ displayMoney(row.variance_value ?? null) }}
                </td>
                <td class="px-4 py-2">
                  <span
                    class="rounded-full px-2 py-0.5 text-[9px] font-bold"
                    :class="row.is_anchored ? 'bg-success/10 text-success' : 'bg-text-disabled/10 text-text-secondary'"
                  >
                    {{ row.is_anchored ? 'anchored' : 'book_only' }}
                  </span>
                </td>
              </tr>
            </tbody>
          </table>
          <p v-if="variance.data.length === 0" class="p-8 text-center text-xs text-text-secondary">
            Tidak ada data variansi BOM untuk filter ini.
          </p>
        </section>

        <div class="flex items-center justify-between text-[11px] text-text-secondary">
          <span>Halaman {{ variance.meta.current_page }} dari {{ variance.meta.last_page }} · {{ variance.meta.total }} bahan</span>
          <div class="flex gap-2">
            <button
              type="button"
              class="rounded-lg border border-custom-border px-3 py-1.5 disabled:opacity-40"
              :disabled="variance.meta.current_page <= 1"
              @click="changePage(variance.meta.current_page - 1)"
            >
              Sebelumnya
            </button>
            <button
              type="button"
              class="rounded-lg border border-custom-border px-3 py-1.5 disabled:opacity-40"
              :disabled="variance.meta.current_page >= variance.meta.last_page"
              @click="changePage(variance.meta.current_page + 1)"
            >
              Berikutnya
            </button>
          </div>
        </div>
      </template>
    </template>

    <!-- ========================================== -->
    <!-- WASTE & SHRINKAGE                          -->
    <!-- ========================================== -->
    <template v-else-if="props.activeTab === 'waste'">
      <section class="flex flex-wrap items-end gap-3 rounded-2xl border border-white/60 bg-white/40 p-4">
        <label class="text-[11px]">
          <span class="font-semibold text-text-secondary">Kategori</span>
          <select
            v-model="categoryId"
            aria-label="Filter kategori waste"
            class="mt-1 block rounded-xl border border-custom-border bg-surface px-3 py-1.5"
          >
            <option value="">Semua kategori</option>
            <option v-for="option in categoryOptions" :key="option.value" :value="option.value">
              {{ option.label }}
            </option>
          </select>
        </label>
        <label class="min-w-48 flex-1 text-[11px]">
          <span class="font-semibold text-text-secondary">Cari bahan</span>
          <input
            v-model="search"
            aria-label="Cari bahan waste"
            class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-1.5"
            placeholder="Nama atau SKU bahan"
            @keyup.enter="applyFilters"
          />
        </label>
        <button type="button" class="rounded-xl bg-primary px-4 py-2 text-[11px] font-bold text-surface" @click="applyFilters">
          Terapkan
        </button>
      </section>

      <template v-if="waste && wasteKpis">
        <section class="grid grid-cols-2 gap-3 lg:grid-cols-5">
          <div class="rounded-2xl border border-white/60 bg-white/40 p-4">
            <p class="text-[10px] font-bold uppercase text-text-secondary">Gross Waste</p>
            <p class="mt-1 text-xl font-black tabular-nums">{{ displayQty(wasteKpis.gross_waste_qty) }}</p>
          </div>
          <div class="rounded-2xl border border-white/60 bg-white/40 p-4">
            <p class="text-[10px] font-bold uppercase text-text-secondary">Reversed</p>
            <p class="mt-1 text-xl font-black tabular-nums">{{ displayQty(wasteKpis.reversed_waste_qty) }}</p>
          </div>
          <div class="rounded-2xl border border-white/60 bg-white/40 p-4">
            <p class="text-[10px] font-bold uppercase text-text-secondary">Net Waste</p>
            <p class="mt-1 text-xl font-black tabular-nums">{{ displayQty(wasteKpis.net_waste_qty) }}</p>
          </div>
          <div class="rounded-2xl border border-white/60 bg-white/40 p-4">
            <p class="text-[10px] font-bold uppercase text-text-secondary">Waste Rate</p>
            <p class="mt-1 text-xl font-black tabular-nums">{{ displayPercent(wasteKpis.waste_rate_percent) }}</p>
            <p class="text-[9px] text-text-secondary">Net waste / net penjualan</p>
          </div>
          <div v-if="canViewFinancials" class="rounded-2xl border border-white/60 bg-white/40 p-4">
            <p class="text-[10px] font-bold uppercase text-text-secondary">Net Waste Value</p>
            <p class="mt-1 text-lg font-black tabular-nums" :title="moneyTitle(wasteKpis.net_waste_value)">
              {{ displayMoney(wasteKpis.net_waste_value) }}
            </p>
          </div>
        </section>

        <div
          v-if="canViewFinancials && wasteKpis.has_legacy_unvalued"
          data-testid="legacy-unvalued-banner"
          class="rounded-2xl border border-warning/30 bg-warning/10 p-3 text-xs font-medium text-warning"
        >
          Sebanyak {{ wasteKpis.unvalued_movements_count ?? 0 }} mutasi historis belum memiliki
          snapshot biaya dan tidak dimasukkan ke total Rp.
        </div>

        <section class="rounded-2xl border border-white/60 bg-white/40 p-5">
          <h2 class="mb-3 text-sm font-bold">Tren Waste Harian</h2>
          <TrendChart :points="wasteTrendPoints" metric="net_waste_qty" aria-label="Tren waste harian" />
        </section>

        <div class="grid gap-4 xl:grid-cols-2">
          <section class="rounded-2xl border border-white/60 bg-white/40 p-5">
            <h2 class="mb-3 text-sm font-bold">Top Waste Drivers</h2>
            <table class="w-full text-left text-[11px]">
              <thead class="text-[9px] uppercase text-text-secondary">
                <tr>
                  <th class="py-1">Bahan</th>
                  <th class="py-1 text-right">Gross</th>
                  <th class="py-1 text-right">Reversed</th>
                  <th class="py-1 text-right">Net</th>
                  <th v-if="canViewFinancials" class="py-1 text-right">Nilai</th>
                </tr>
              </thead>
              <tbody>
                <tr
                  v-for="driver in wasteDrivers"
                  :key="driver.raw_material_id"
                  class="cursor-pointer border-t border-custom-border/50 hover:bg-white/50"
                  @click="goToStockCard(driver.raw_material_id)"
                >
                  <td class="py-1.5 font-semibold">
                    <button
                      type="button"
                      class="text-left text-primary hover:underline"
                      @click.stop="goToStockCard(driver.raw_material_id)"
                    >
                      {{ driver.material_name }}
                    </button>
                    <p class="text-[9px] text-text-secondary">{{ driver.sku }}</p>
                  </td>
                  <td class="py-1.5 text-right tabular-nums">{{ displayQty(driver.gross_waste_qty) }}</td>
                  <td class="py-1.5 text-right tabular-nums">{{ displayQty(driver.reversed_waste_qty) }}</td>
                  <td class="py-1.5 text-right font-semibold tabular-nums">{{ displayQty(driver.net_waste_qty) }}</td>
                  <td v-if="canViewFinancials" class="py-1.5 text-right tabular-nums" :title="moneyTitle(driver.net_waste_value)">
                    {{ displayMoney(driver.net_waste_value) }}
                  </td>
                </tr>
              </tbody>
            </table>
            <p v-if="wasteDrivers.length === 0" class="py-4 text-center text-[11px] text-text-secondary">
              Belum ada waste pada periode ini.
            </p>
          </section>

          <section class="rounded-2xl border border-white/60 bg-white/40 p-5">
            <h2 class="mb-3 text-sm font-bold">Breakdown Alasan</h2>
            <table class="w-full text-left text-[11px]">
              <thead class="text-[9px] uppercase text-text-secondary">
                <tr>
                  <th class="py-1">Alasan</th>
                  <th class="py-1 text-right">Gross</th>
                  <th class="py-1 text-right">Reversed</th>
                  <th class="py-1 text-right">Net</th>
                  <th v-if="canViewFinancials" class="py-1 text-right">Nilai</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="reason in wasteReasons" :key="reason.reason" class="border-t border-custom-border/50">
                  <td class="py-1.5">{{ reason.reason }}</td>
                  <td class="py-1.5 text-right tabular-nums">{{ displayQty(reason.gross_waste_qty) }}</td>
                  <td class="py-1.5 text-right tabular-nums">{{ displayQty(reason.reversed_waste_qty) }}</td>
                  <td class="py-1.5 text-right font-semibold tabular-nums">{{ displayQty(reason.net_waste_qty) }}</td>
                  <td v-if="canViewFinancials" class="py-1.5 text-right tabular-nums" :title="moneyTitle(reason.net_waste_value)">
                    {{ displayMoney(reason.net_waste_value) }}
                  </td>
                </tr>
              </tbody>
            </table>
            <p v-if="wasteReasons.length === 0" class="py-4 text-center text-[11px] text-text-secondary">
              Belum ada alasan waste.
            </p>
          </section>
        </div>

        <section class="overflow-x-auto rounded-2xl border border-white/60 bg-white/40">
          <table class="w-full min-w-[1000px] text-left text-[11px]">
            <thead class="border-b border-custom-border bg-background/60 text-[9px] uppercase text-text-secondary">
              <tr>
                <th class="px-4 py-2">Waktu</th>
                <th class="px-4 py-2">Bahan</th>
                <th class="px-4 py-2 text-right">Waste</th>
                <th class="px-4 py-2 text-right">Reversed</th>
                <th class="px-4 py-2 text-right">Net</th>
                <th class="px-4 py-2">Alasan</th>
                <th class="px-4 py-2">Referensi</th>
                <th class="px-4 py-2">Aktor</th>
                <th v-if="canViewFinancials" class="px-4 py-2 text-right">Nilai</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="row in waste.data" :key="row.id" class="border-b border-custom-border/40 last:border-0">
                <td class="px-4 py-2 whitespace-nowrap">{{ formatLocalTime(row.created_at_local ?? row.created_at) }}</td>
                <td class="px-4 py-2">
                  <button
                    type="button"
                    class="text-left font-semibold text-primary hover:underline"
                    @click="goToStockCard(row.raw_material_id)"
                  >
                    {{ row.material_name }}
                  </button>
                  <p class="text-[9px] text-text-secondary">{{ row.sku }}</p>
                </td>
                <td class="px-4 py-2 text-right tabular-nums">{{ displayQty(row.waste_qty) }}</td>
                <td class="px-4 py-2 text-right tabular-nums">{{ displayQty(row.reversed_qty) }}</td>
                <td class="px-4 py-2 text-right font-semibold tabular-nums">{{ displayQty(row.net_waste_qty) }}</td>
                <td class="px-4 py-2">
                  {{ row.reason }}
                  <span v-if="row.is_reversed" class="ml-1 rounded-full bg-info/10 px-2 py-0.5 text-[9px] font-bold text-info">
                    Dikoreksi
                  </span>
                </td>
                <td class="px-4 py-2 font-mono">{{ row.reference_id ?? '—' }}</td>
                <td class="px-4 py-2">{{ row.user_name ?? '—' }}</td>
                <td v-if="canViewFinancials" class="px-4 py-2 text-right tabular-nums" :title="moneyTitle(row.value_delta)">
                  {{ displayMoney(row.value_delta) }}
                </td>
              </tr>
            </tbody>
          </table>
          <p v-if="waste.data.length === 0" class="p-8 text-center text-xs text-text-secondary">
            Tidak ada mutasi waste pada periode ini.
          </p>
        </section>

        <div class="flex items-center justify-between text-[11px] text-text-secondary">
          <span>Halaman {{ waste.meta.current_page }} dari {{ waste.meta.last_page }} · {{ waste.meta.total }} mutasi</span>
          <div class="flex gap-2">
            <button
              type="button"
              class="rounded-lg border border-custom-border px-3 py-1.5 disabled:opacity-40"
              :disabled="waste.meta.current_page <= 1"
              @click="changePage(waste.meta.current_page - 1)"
            >
              Sebelumnya
            </button>
            <button
              type="button"
              class="rounded-lg border border-custom-border px-3 py-1.5 disabled:opacity-40"
              :disabled="waste.meta.current_page >= waste.meta.last_page"
              @click="changePage(waste.meta.current_page + 1)"
            >
              Berikutnya
            </button>
          </div>
        </div>
      </template>
    </template>

    <!-- ========================================== -->
    <!-- KARTU STOK                                 -->
    <!-- ========================================== -->
    <template v-else-if="props.activeTab === 'kartu-stok'">
      <section class="flex flex-wrap items-end gap-3 rounded-2xl border border-white/60 bg-white/40 p-4">
        <label class="min-w-64 flex-1 text-[11px]">
          <span class="font-semibold text-text-secondary">Bahan (wajib)</span>
          <select
            v-model="selectedStockCardMaterial"
            aria-label="Pilih bahan kartu stok"
            class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-1.5"
          >
            <option value="">— Pilih bahan —</option>
            <option v-for="option in materialOptions" :key="option.value" :value="option.value">
              {{ option.label }}
            </option>
          </select>
        </label>
        <label class="text-[11px]">
          <span class="font-semibold text-text-secondary">Tipe Mutasi</span>
          <select
            v-model="stockCardMovementType"
            aria-label="Filter tipe mutasi kartu stok"
            class="mt-1 block rounded-xl border border-custom-border bg-surface px-3 py-1.5"
          >
            <option value="">Semua tipe</option>
            <optgroup v-for="group in MOVEMENT_TYPE_FILTER_GROUPS" :key="group.label" :label="group.label">
              <option v-for="type in group.types" :key="type" :value="type">
                {{ type }} — {{ movementMeta(type).title }}
              </option>
            </optgroup>
          </select>
        </label>
        <button
          type="button"
          class="rounded-xl bg-primary px-4 py-2 text-[11px] font-bold text-surface disabled:opacity-40"
          :disabled="stockCardMaterialId === ''"
          @click="applyFilters"
        >
          Terapkan
        </button>
      </section>

      <p v-if="stockCardMaterialId === ''" class="rounded-2xl border border-custom-border bg-white/40 p-8 text-center text-xs text-text-secondary">
        Pilih bahan untuk menampilkan kartu stok.
      </p>

      <template v-else-if="stockCard">
        <section class="grid grid-cols-2 gap-3 lg:grid-cols-5">
          <div class="rounded-2xl border border-white/60 bg-white/40 p-4">
            <p class="text-[10px] font-bold uppercase text-text-secondary">Saldo Awal</p>
            <p class="mt-1 text-xl font-black tabular-nums">{{ displayQty(stockCard.period_opening_qty, stockUnit) }}</p>
          </div>
          <div class="rounded-2xl border border-white/60 bg-white/40 p-4">
            <p class="text-[10px] font-bold uppercase text-text-secondary">Saldo Akhir</p>
            <p class="mt-1 text-xl font-black tabular-nums">{{ displayQty(stockCard.period_closing_qty, stockUnit) }}</p>
          </div>
          <div v-if="canViewFinancials" class="rounded-2xl border border-white/60 bg-white/40 p-4">
            <p class="text-[10px] font-bold uppercase text-text-secondary">Nilai Awal Periode</p>
            <p class="mt-1 text-lg font-black tabular-nums" :title="moneyTitle(stockCard.period_opening_value)">
              {{ displayMoney(stockCard.period_opening_value) }}
            </p>
          </div>
          <div v-if="canViewFinancials" class="rounded-2xl border border-white/60 bg-white/40 p-4">
            <p class="text-[10px] font-bold uppercase text-text-secondary">Nilai Akhir Periode</p>
            <p class="mt-1 text-lg font-black tabular-nums" :title="moneyTitle(stockCard.period_closing_value)">
              {{ displayMoney(stockCard.period_closing_value) }}
            </p>
          </div>
          <div v-if="canViewFinancials" class="rounded-2xl border border-white/60 bg-white/40 p-4">
            <p class="text-[10px] font-bold uppercase text-text-secondary">Selisih Nilai</p>
            <p class="mt-1 text-lg font-black tabular-nums" :title="moneyTitle(stockCard.value_delta)">
              {{ displayMoney(stockCard.value_delta) }}
            </p>
          </div>
        </section>

        <div
          v-if="canViewFinancials && stockCard.has_legacy_unvalued"
          data-testid="legacy-unvalued-banner"
          class="rounded-2xl border border-warning/30 bg-warning/10 p-3 text-xs font-medium text-warning"
        >
          Sebanyak {{ stockCard.unvalued_movements_count ?? 0 }} mutasi historis belum memiliki
          snapshot biaya dan tidak dimasukkan ke total Rp.
        </div>

        <p class="text-[11px] text-text-secondary">
          Kartu Stok: <strong class="text-text-primary">{{ stockMaterialName }}</strong>.
          <template v-if="stockCardMovementType !== ''">
            Saldo header tetap saldo penuh periode; filter tipe mutasi hanya memfilter baris riwayat.
          </template>
        </p>

        <section class="overflow-x-auto rounded-2xl border border-white/60 bg-white/40">
          <table class="w-full min-w-[1050px] text-left text-[11px]">
            <thead class="border-b border-custom-border bg-background/60 text-[9px] uppercase text-text-secondary">
              <tr>
                <th class="px-4 py-2">Waktu</th>
                <th class="px-4 py-2">Tipe</th>
                <th class="px-4 py-2 text-right">Qty Delta</th>
                <th class="px-4 py-2 text-right">Saldo Sebelum</th>
                <th class="px-4 py-2 text-right">Saldo Sesudah</th>
                <th class="px-4 py-2">Alasan</th>
                <th class="px-4 py-2">Referensi</th>
                <th class="px-4 py-2">Aktor</th>
                <th v-if="canViewFinancials" class="px-4 py-2 text-right">Nilai</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="row in stockCard.data"
                :key="row.id"
                class="cursor-pointer border-b border-custom-border/40 last:border-0 hover:bg-white/50"
                data-testid="stock-card-row"
                @click="openStockCardRow(row)"
              >
                <td class="px-4 py-2 whitespace-nowrap">{{ formatLocalTime(row.created_at_local ?? row.created_at) }}</td>
                <td class="px-4 py-2">
                  <span
                    class="inline-flex rounded-lg px-2 py-0.5 text-[9px] font-bold"
                    :class="`${movementMeta(row.movement_type).bg} ${movementMeta(row.movement_type).text}`"
                  >
                    {{ movementMeta(row.movement_type).title }}
                  </span>
                </td>
                <td class="px-4 py-2 text-right font-semibold tabular-nums">{{ displayQty(row.qty_delta) }}</td>
                <td class="px-4 py-2 text-right tabular-nums">{{ displayQty(row.balance_before) }}</td>
                <td class="px-4 py-2 text-right font-bold tabular-nums">{{ displayQty(row.balance_after) }}</td>
                <td class="px-4 py-2">{{ row.reason }}</td>
                <td class="px-4 py-2 font-mono">
                  {{ row.reference_id ?? '—' }}
                  <span v-if="row.reference_movement_id" class="block text-[9px] text-info">
                    Ref #{{ row.reference_movement_id }}
                  </span>
                </td>
                <td class="px-4 py-2">{{ row.user_name ?? '—' }}</td>
                <td v-if="canViewFinancials" class="px-4 py-2 text-right tabular-nums" :title="moneyTitle(row.value_delta)">
                  {{ displayMoney(row.value_delta) }}
                </td>
              </tr>
            </tbody>
          </table>
          <p v-if="stockCard.data.length === 0" class="p-8 text-center text-xs text-text-secondary">
            Tidak ada mutasi sesuai filter pada periode ini.
          </p>
        </section>

        <div class="flex items-center justify-between text-[11px] text-text-secondary">
          <span>Halaman {{ stockCard.meta.current_page }} dari {{ stockCard.meta.last_page }} · {{ stockCard.meta.total }} mutasi</span>
          <div class="flex gap-2">
            <button
              type="button"
              class="rounded-lg border border-custom-border px-3 py-1.5 disabled:opacity-40"
              :disabled="stockCard.meta.current_page <= 1"
              @click="changePage(stockCard.meta.current_page - 1)"
            >
              Sebelumnya
            </button>
            <button
              type="button"
              class="rounded-lg border border-custom-border px-3 py-1.5 disabled:opacity-40"
              :disabled="stockCard.meta.current_page >= stockCard.meta.last_page"
              @click="changePage(stockCard.meta.current_page + 1)"
            >
              Berikutnya
            </button>
          </div>
        </div>
      </template>
    </template>

    <MovementDetailModal
      :is-open="detailOpen"
      :movement="detailMovement"
      @close="detailOpen = false"
    />
  </div>
</template>
