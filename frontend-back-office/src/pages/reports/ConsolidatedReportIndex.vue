<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { storeToRefs } from 'pinia';
import { useAuthStore } from '@/shared/stores/authStore';
import { useActiveOutletStore } from '@/shared/stores/activeOutletStore';
import ReportDateRangePicker from '@/features/reports/components/ReportDateRangePicker.vue';
import TrendChart from '@/features/reports/components/TrendChart.vue';
import { useConsolidatedReportStore } from '@/features/reports/consolidated/stores/consolidatedReportStore';
import { formatPercent, formatReportMoney } from '@/features/reports/utils/format';
import { formatApiNumber } from '@/features/inventory/shared/utils/inventoryNumber';
import { ageBadgeLabel } from '@/features/inventory/transfers/utils/transferDisplay';
import type { ReportFilters } from '@shared/types/report';
import type {
  ConsolidatedReportFilters,
  ConsolidatedTzMode,
} from '@/features/reports/consolidated/types/consolidated';

type ConsolidatedTab = 'sales' | 'inventory';

const route = useRoute();
const router = useRouter();
const authStore = useAuthStore();
const outletStore = useActiveOutletStore();
const store = useConsolidatedReportStore();
const { sales, inventory, isLoading, isExporting, errorMessage } = storeToRefs(store);
const { outlets } = storeToRefs(outletStore);

const role = computed(() => authStore.user?.role ?? null);
const isAdmin = computed(() => role.value === 'admin');
const canViewSales = computed(() => role.value === 'admin' || role.value === 'manager');
const canViewValuation = computed(() => role.value === 'admin' || role.value === 'manager');

const tabFromQuery = (): ConsolidatedTab => {
  const raw = Array.isArray(route.query.tab) ? route.query.tab[0] : route.query.tab;
  if (raw === 'stok' || raw === 'inventory') return 'inventory';
  if ((raw === 'penjualan' || raw === 'sales') && canViewSales.value) return 'sales';
  return canViewSales.value ? 'sales' : 'inventory';
};

const activeTab = ref<ConsolidatedTab>(tabFromQuery());
const range = ref<ReportFilters>({ preset: 'today' });
const selectedOutletIds = ref<number[]>([]);
const includeInactive = ref(false);
const tzMode = ref<ConsolidatedTzMode>('outlet_local');
const referenceTimezone = ref('Asia/Makassar');

const timezoneOptions = ['Asia/Makassar', 'Asia/Jakarta', 'Asia/Jayapura', 'UTC'] as const;

const tabs = computed(() =>
  [
    ...(canViewSales.value ? [{ value: 'sales' as const, label: 'Penjualan' }] : []),
    { value: 'inventory' as const, label: 'Stok & In-Transit' },
  ],
);

const salesSummary = computed(() => sales.value?.data.summary ?? null);
const inventorySummary = computed(() => inventory.value?.data.summary ?? null);
const salesTrendPoints = computed(() =>
  (sales.value?.data.trend ?? []).map((point) => ({
    bucket: point.date,
    label: formatShortDate(point.date),
    grand_total: point.grand_total,
    order_count: point.completed_order_count,
  })),
);

const buildParams = (): ConsolidatedReportFilters => ({
  ...range.value,
  ...(selectedOutletIds.value.length > 0 ? { outlet_ids: [...selectedOutletIds.value] } : {}),
  ...(isAdmin.value && includeInactive.value ? { include_inactive: true } : {}),
  tz_mode: tzMode.value,
  ...(tzMode.value === 'reference_tz' ? { reference_timezone: referenceTimezone.value } : {}),
});

const loadActive = async (): Promise<void> => {
  const params = buildParams();
  if (activeTab.value === 'sales') {
    await store.loadSales(params);
    return;
  }
  await store.loadInventory(params);
};

const applyFilters = (): void => {
  void loadActive();
};

const onRangeChange = (filters: ReportFilters): void => {
  range.value = { ...filters };
  void loadActive();
};

const selectTab = (tab: ConsolidatedTab): void => {
  if (tab === 'sales' && !canViewSales.value) return;
  activeTab.value = tab;
  void router.replace({
    path: route.path,
    query: { ...route.query, tab: tab === 'sales' ? 'penjualan' : 'stok' },
  });
  void loadActive();
};

const exportCurrent = (): void => {
  void store.exportCsv(activeTab.value, buildParams());
};

const toggleOutlet = (id: number): void => {
  selectedOutletIds.value = selectedOutletIds.value.includes(id)
    ? selectedOutletIds.value.filter((value) => value !== id)
    : [...selectedOutletIds.value, id];
};

const onIncludeInactiveChange = (): void => {
  if (includeInactive.value) return;
  const activeIds = new Set(outlets.value.filter((o) => o.is_active).map((o) => o.id));
  selectedOutletIds.value = selectedOutletIds.value.filter((id) => activeIds.has(id));
};

const formatMoney = (value: string | null | undefined): string =>
  value === null || value === undefined ? '—' : formatReportMoney(value);

const formatPercentValue = (value: string | null | undefined): string =>
  value === null || value === undefined ? '—' : formatPercent(value);

const formatQty = (value: string | null | undefined): string => formatApiNumber(value, 4);

function formatShortDate(date: string): string {
  const parsed = new Date(`${date}T00:00:00Z`);
  if (Number.isNaN(parsed.getTime())) return date;
  return parsed.toLocaleDateString('id-ID', { day: '2-digit', month: 'short', timeZone: 'UTC' });
}

const formatUtc = (value: string): string => {
  const parsed = new Date(value);
  if (Number.isNaN(parsed.getTime())) return value;
  return parsed.toLocaleString('id-ID', {
    day: '2-digit',
    month: 'short',
    hour: '2-digit',
    minute: '2-digit',
    timeZone: 'UTC',
  }) + ' UTC';
};

const timezoneModeLabel = computed(() => {
  const period = activeTab.value === 'sales' ? sales.value?.period : inventory.value?.period;
  if (!period) return tzMode.value === 'reference_tz' ? `Zona referensi ${referenceTimezone.value}` : 'Zona lokal per outlet';
  return period.tz_mode === 'reference_tz'
    ? `Zona referensi ${period.reference_timezone ?? referenceTimezone.value}`
    : 'Zona lokal per outlet (jendela UTC per zona)';
});

const currentMeta = computed(() =>
  activeTab.value === 'sales' ? sales.value?.meta ?? null : inventory.value?.meta ?? null,
);

const periodLabel = computed(() => {
  const period = activeTab.value === 'sales' ? sales.value?.period : inventory.value?.period;
  return period ? `${period.date_from} s.d. ${period.date_to}` : '';
});

watch(
  () => route.query.tab,
  () => {
    const next = tabFromQuery();
    if (next !== activeTab.value) {
      activeTab.value = next;
      void loadActive();
    }
  },
);

onMounted(() => {
  if (activeTab.value === 'sales') {
    void router.replace({ path: route.path, query: { ...route.query, tab: 'penjualan' } });
  } else if (route.query.tab === undefined) {
    void router.replace({ path: route.path, query: { ...route.query, tab: 'stok' } });
  }
  void loadActive();
});
</script>

<template>
  <div class="flex flex-col gap-5 pb-12">
    <header class="flex flex-wrap items-start justify-between gap-4 rounded-3xl border border-custom-border bg-surface p-6 shadow-sm">
      <div>
        <h1 class="text-2xl font-bold text-text-primary">Laporan Konsolidasi</h1>
        <p class="mt-1 max-w-2xl text-sm text-text-secondary">
          Roll-up lintas outlet dengan jendela waktu lokal per outlet atau satu zona referensi.
        </p>
        <p class="mt-1 text-[11px] font-semibold text-primary" data-testid="consolidated-tz-mode">
          {{ timezoneModeLabel }}
        </p>
      </div>
      <div class="flex flex-wrap items-center gap-2">
        <ReportDateRangePicker :filters="range" :is-loading="isLoading" @change="onRangeChange" />
        <button
          type="button"
          data-testid="consolidated-export"
          class="rounded-xl border border-custom-border px-4 py-2 text-xs font-semibold hover:bg-white/60 disabled:opacity-50"
          :disabled="isExporting"
          @click="exportCurrent"
        >
          {{ isExporting ? 'Mengekspor...' : 'Ekspor CSV' }}
        </button>
      </div>
    </header>

    <section class="flex flex-wrap items-end gap-3 rounded-2xl border border-white/60 bg-white/40 p-4">
      <div class="text-[11px]">
        <p class="font-semibold text-text-secondary">Outlet</p>
        <div class="mt-1 flex flex-wrap gap-2">
          <label
            v-for="outlet in outlets"
            :key="outlet.id"
            class="flex items-center gap-1.5 rounded-lg border border-custom-border bg-surface px-2 py-1"
          >
            <input
              type="checkbox"
              :checked="selectedOutletIds.includes(outlet.id)"
              :disabled="isAdmin ? false : !outlet.is_active"
              :aria-label="`Sertakan ${outlet.code}`"
              @change="toggleOutlet(outlet.id)"
            />
            <span>{{ outlet.code }}</span>
            <span class="text-[9px] text-text-secondary">{{ outlet.timezone }}</span>
            <span v-if="!outlet.is_active" class="text-[9px] font-bold text-error">nonaktif</span>
          </label>
        </div>
        <p class="mt-1 text-[10px] text-text-secondary">Tanpa pilihan = semua outlet yang dapat diakses.</p>
      </div>

      <label class="text-[11px] font-semibold text-text-secondary">
        Mode zona waktu
        <select
          v-model="tzMode"
          aria-label="Mode zona waktu"
          class="mt-1 block rounded-xl border border-custom-border bg-surface px-3 py-1.5"
        >
          <option value="outlet_local">Lokal per outlet</option>
          <option value="reference_tz">Satu zona referensi</option>
        </select>
      </label>

      <label v-if="tzMode === 'reference_tz'" class="text-[11px] font-semibold text-text-secondary">
        Zona referensi
        <select
          v-model="referenceTimezone"
          aria-label="Zona waktu referensi"
          class="mt-1 block rounded-xl border border-custom-border bg-surface px-3 py-1.5"
        >
          <option v-for="timezone in timezoneOptions" :key="timezone" :value="timezone">
            {{ timezone }}
          </option>
        </select>
      </label>

      <label
        v-if="isAdmin"
        class="flex items-center gap-2 pb-1 text-[11px] font-semibold text-text-secondary"
      >
        <input
          v-model="includeInactive"
          type="checkbox"
          aria-label="Sertakan outlet nonaktif"
          @change="onIncludeInactiveChange"
        />
        Sertakan outlet nonaktif
      </label>

      <button
        type="button"
        data-testid="consolidated-apply"
        class="ml-auto rounded-xl bg-primary px-4 py-2 text-[11px] font-bold text-surface disabled:opacity-50"
        :disabled="isLoading"
        @click="applyFilters"
      >
        {{ isLoading ? 'Memuat...' : 'Terapkan Filter' }}
      </button>
    </section>

    <p v-if="errorMessage" role="alert" class="rounded-2xl border border-error/30 bg-error/5 p-4 text-xs font-semibold text-error">
      {{ errorMessage }}
    </p>

    <nav class="flex flex-wrap gap-2" role="tablist" aria-label="Tab laporan konsolidasi">
      <button
        v-for="tab in tabs"
        :key="tab.value"
        type="button"
        role="tab"
        :data-tab="tab.value"
        :aria-selected="activeTab === tab.value"
        class="rounded-xl border px-4 py-2 text-xs font-semibold transition"
        :class="activeTab === tab.value
          ? 'border-primary bg-primary/10 text-primary'
          : 'border-custom-border text-text-secondary hover:bg-white/60'"
        @click="selectTab(tab.value)"
      >
        {{ tab.label }}
      </button>
    </nav>

    <p v-if="isLoading" class="py-8 text-center text-xs text-text-secondary">Memuat laporan konsolidasi...</p>

    <!-- ========================================== -->
    <!-- PENJUALAN                                   -->
    <!-- ========================================== -->
    <template v-else-if="activeTab === 'sales' && canViewSales && sales && salesSummary">
      <section data-testid="consolidated-sales-summary" class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <div class="rounded-2xl border border-white/60 bg-white/40 p-4">
          <p class="text-[10px] font-bold uppercase text-text-secondary">Grand Total</p>
          <p class="mt-1 text-lg font-black tabular-nums">{{ formatMoney(salesSummary.grand_total) }}</p>
        </div>
        <div class="rounded-2xl border border-white/60 bg-white/40 p-4">
          <p class="text-[10px] font-bold uppercase text-text-secondary">AOV Total</p>
          <p class="mt-1 text-lg font-black tabular-nums" data-testid="consolidated-aov-total">
            {{ formatMoney(salesSummary.aov_total) }}
          </p>
        </div>
        <div class="rounded-2xl border border-white/60 bg-white/40 p-4">
          <p class="text-[10px] font-bold uppercase text-text-secondary">Pendapatan Bersih</p>
          <p class="mt-1 text-lg font-black tabular-nums">{{ formatMoney(salesSummary.net_proceeds) }}</p>
        </div>
        <div class="rounded-2xl border border-white/60 bg-white/40 p-4">
          <p class="text-[10px] font-bold uppercase text-text-secondary">Order Selesai</p>
          <p class="mt-1 text-lg font-black tabular-nums">{{ salesSummary.completed_order_count }}</p>
          <p class="text-[10px] text-text-secondary">{{ salesSummary.costed_order_count }} costed</p>
        </div>
        <div class="rounded-2xl border border-white/60 bg-white/40 p-4">
          <p class="text-[10px] font-bold uppercase text-text-secondary">Gross Margin</p>
          <p class="mt-1 text-lg font-black tabular-nums">{{ formatPercentValue(salesSummary.gross_margin_pct) }}</p>
          <p class="text-[10px] text-text-secondary">dari total costed net</p>
        </div>
        <div class="rounded-2xl border border-white/60 bg-white/40 p-4">
          <p class="text-[10px] font-bold uppercase text-text-secondary">Food Cost</p>
          <p class="mt-1 text-lg font-black tabular-nums">{{ formatPercentValue(salesSummary.food_cost_pct) }}</p>
        </div>
        <div class="rounded-2xl border border-white/60 bg-white/40 p-4">
          <p class="text-[10px] font-bold uppercase text-text-secondary">Order Tanpa Nilai</p>
          <p class="mt-1 text-lg font-black tabular-nums" data-testid="consolidated-unvalued-orders">
            {{ salesSummary.unvalued_order_count }}
          </p>
          <p class="text-[10px] text-text-secondary">dipisah dari margin</p>
        </div>
        <div class="rounded-2xl border border-white/60 bg-white/40 p-4">
          <p class="text-[10px] font-bold uppercase text-text-secondary">Cakupan HPP</p>
          <p class="mt-1 text-lg font-black tabular-nums">{{ formatPercentValue(salesSummary.hpp_coverage_percent) }}</p>
        </div>
      </section>

      <section class="rounded-2xl border border-white/60 bg-white/40 p-5">
        <h2 class="mb-3 text-sm font-bold">Tren Penjualan Harian</h2>
        <TrendChart :points="salesTrendPoints" aria-label="Tren penjualan konsolidasi" />
      </section>

      <section class="overflow-x-auto rounded-2xl border border-white/60 bg-white/40 p-5">
        <h2 class="mb-3 text-sm font-bold">Perbandingan Outlet</h2>
        <table class="w-full min-w-[920px] text-left text-[11px]">
          <thead class="text-[9px] uppercase text-text-secondary">
            <tr>
              <th class="py-1.5">Outlet</th>
              <th class="py-1.5">Zona &amp; Jendela</th>
              <th class="py-1.5 text-right">Order</th>
              <th class="py-1.5 text-right">Grand Total</th>
              <th class="py-1.5 text-right">AOV</th>
              <th class="py-1.5 text-right">Bersih</th>
              <th class="py-1.5 text-right">Gross Margin</th>
              <th class="py-1.5 text-right">Food Cost</th>
              <th class="py-1.5 text-right">Tanpa Nilai</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="row in sales.data.by_outlet"
              :key="row.outlet_id"
              class="border-t border-custom-border/50"
            >
              <td class="py-2">
                <p class="font-semibold">{{ row.outlet_code }} — {{ row.outlet_name }}</p>
                <span v-if="!row.is_active" class="text-[9px] font-bold text-error">nonaktif</span>
              </td>
              <td class="py-2">
                <span
                  data-testid="outlet-timezone-badge"
                  class="rounded-full bg-primary/10 px-2 py-0.5 text-[10px] font-semibold text-primary"
                >
                  {{ row.timezone }}
                </span>
                <p class="mt-0.5 text-[9px] text-text-secondary">
                  {{ row.date_from }} s.d. {{ row.date_to }} ·
                  {{ formatUtc(row.window_start_utc) }} – {{ formatUtc(row.window_end_utc) }}
                </p>
              </td>
              <td class="py-2 text-right tabular-nums">{{ row.completed_order_count }}</td>
              <td class="py-2 text-right tabular-nums">{{ formatMoney(row.grand_total) }}</td>
              <td class="py-2 text-right tabular-nums">{{ formatMoney(row.aov_total) }}</td>
              <td class="py-2 text-right tabular-nums">{{ formatMoney(row.net_proceeds) }}</td>
              <td class="py-2 text-right tabular-nums">{{ formatPercentValue(row.gross_margin_pct) }}</td>
              <td class="py-2 text-right tabular-nums">{{ formatPercentValue(row.food_cost_pct) }}</td>
              <td class="py-2 text-right tabular-nums">{{ row.unvalued_order_count }}</td>
            </tr>
          </tbody>
        </table>
      </section>
    </template>

    <!-- ========================================== -->
    <!-- STOK & IN-TRANSIT                           -->
    <!-- ========================================== -->
    <template v-else-if="activeTab === 'inventory' && inventory && inventorySummary">
      <section data-testid="consolidated-inventory-summary" class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <div class="rounded-2xl border border-white/60 bg-white/40 p-4">
          <p class="text-[10px] font-bold uppercase text-text-secondary">Total Stok Outlet</p>
          <p class="mt-1 text-lg font-black tabular-nums">{{ formatQty(inventorySummary.inventory_qty) }}</p>
          <p class="text-[10px] text-text-secondary">{{ inventorySummary.outlet_count }} outlet</p>
        </div>
        <div class="rounded-2xl border border-white/60 bg-white/40 p-4">
          <p class="text-[10px] font-bold uppercase text-text-secondary">Stok In-Transit</p>
          <p class="mt-1 text-lg font-black tabular-nums">{{ formatQty(inventorySummary.active_in_transit_qty) }}</p>
          <p class="text-[10px] text-text-secondary">{{ inventorySummary.active_transfer_count }} transfer aktif</p>
        </div>
        <div class="rounded-2xl border border-white/60 bg-white/40 p-4">
          <p class="text-[10px] font-bold uppercase text-text-secondary">Mutasi Net Periode</p>
          <p class="mt-1 text-lg font-black tabular-nums">{{ formatQty(inventorySummary.net_qty_change) }}</p>
          <p class="text-[10px] text-text-secondary">{{ inventorySummary.movement_count }} mutasi</p>
        </div>
        <div class="rounded-2xl border border-white/60 bg-white/40 p-4">
          <p class="text-[10px] font-bold uppercase text-text-secondary">Transfer Periode</p>
          <p class="mt-1 text-lg font-black tabular-nums">
            {{ formatQty(inventorySummary.transfer_in_qty) }} /
            {{ formatQty(inventorySummary.transfer_out_qty) }}
          </p>
          <p class="text-[10px] text-text-secondary">masuk / keluar (qty)</p>
        </div>

        <template v-if="canViewValuation">
          <div class="rounded-2xl border border-white/60 bg-white/40 p-4">
            <p class="text-[10px] font-bold uppercase text-text-secondary">Total Nilai Stok Outlet</p>
            <p class="mt-1 text-lg font-black tabular-nums">
              {{ formatMoney(inventorySummary.outlet_inventory_value) }}
            </p>
            <p v-if="inventorySummary.in_transit_unvalued_item_count" class="text-[10px] text-warning">
              {{ inventorySummary.in_transit_unvalued_item_count }} item in-transit belum bernilai
            </p>
          </div>
          <div class="rounded-2xl border border-white/60 bg-white/40 p-4">
            <p class="text-[10px] font-bold uppercase text-text-secondary">Nilai In-Transit</p>
            <p class="mt-1 text-lg font-black tabular-nums">
              {{ formatMoney(inventorySummary.in_transit_value) }}
            </p>
            <p class="text-[10px] text-text-secondary">ditambahkan ke total perusahaan</p>
          </div>
          <div class="rounded-2xl border border-white/60 bg-white/40 p-4">
            <p class="text-[10px] font-bold uppercase text-text-secondary">Total Company Inventory Value</p>
            <p class="mt-1 text-lg font-black tabular-nums" data-testid="total-company-inventory-value">
              {{ formatMoney(inventorySummary.total_company_inventory_value) }}
            </p>
          </div>
        </template>
      </section>

      <section class="overflow-x-auto rounded-2xl border border-white/60 bg-white/40 p-5">
        <h2 class="mb-1 text-sm font-bold">Stok per Outlet</h2>
        <p class="mb-3 text-[10px] text-text-secondary">
          Jendela waktu mengikuti mode {{ timezoneModeLabel }}. Qty dalam satuan dasar bahan.
        </p>
        <table class="w-full min-w-[980px] text-left text-[11px]">
          <thead class="text-[9px] uppercase text-text-secondary">
            <tr>
              <th class="py-1.5">Outlet</th>
              <th class="py-1.5">Zona &amp; Jendela</th>
              <th class="py-1.5 text-right">Stok</th>
              <th class="py-1.5 text-right">Mutasi Net</th>
              <th class="py-1.5 text-right">Transfer Masuk</th>
              <th class="py-1.5 text-right">Transfer Keluar</th>
              <th class="py-1.5 text-right">Aktif In/Out</th>
              <th v-if="canViewValuation" class="py-1.5 text-right">Nilai Stok</th>
              <th v-if="canViewValuation" class="py-1.5 text-right">Nilai Masuk</th>
              <th v-if="canViewValuation" class="py-1.5 text-right">Nilai Keluar</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in inventory.data.by_outlet" :key="row.outlet_id" class="border-t border-custom-border/50">
              <td class="py-2">
                <p class="font-semibold">{{ row.outlet_code }} — {{ row.outlet_name }}</p>
                <span v-if="!row.is_active" class="text-[9px] font-bold text-error">nonaktif</span>
              </td>
              <td class="py-2">
                <span
                  data-testid="outlet-timezone-badge"
                  class="rounded-full bg-primary/10 px-2 py-0.5 text-[10px] font-semibold text-primary"
                >
                  {{ row.timezone }}
                </span>
                <p class="mt-0.5 text-[9px] text-text-secondary">
                  {{ row.date_from }} s.d. {{ row.date_to }} ·
                  {{ formatUtc(row.window_start_utc) }} – {{ formatUtc(row.window_end_utc) }}
                </p>
              </td>
              <td class="py-2 text-right tabular-nums">{{ formatQty(row.inventory_qty) }}</td>
              <td class="py-2 text-right tabular-nums">{{ formatQty(row.net_qty_change) }}</td>
              <td class="py-2 text-right tabular-nums">{{ formatQty(row.transfer_in_qty) }}</td>
              <td class="py-2 text-right tabular-nums">{{ formatQty(row.transfer_out_qty) }}</td>
              <td class="py-2 text-right tabular-nums">
                {{ row.in_transit_in_count }} / {{ row.in_transit_out_count }}
              </td>
              <td v-if="canViewValuation" class="py-2 text-right tabular-nums">
                {{ formatMoney(row.outlet_inventory_value) }}
              </td>
              <td v-if="canViewValuation" class="py-2 text-right tabular-nums">
                {{ formatMoney(row.in_transit_in_value) }}
              </td>
              <td v-if="canViewValuation" class="py-2 text-right tabular-nums">
                {{ formatMoney(row.in_transit_out_value) }}
              </td>
            </tr>
          </tbody>
        </table>
      </section>

      <section data-testid="consolidated-active-transfers" class="rounded-2xl border border-white/60 bg-white/40 p-5">
        <h2 class="mb-3 text-sm font-bold">Transfer Aktif In-Transit</h2>
        <p v-if="inventory.data.active_transfers.length === 0" class="text-xs text-text-secondary">
          Tidak ada transfer aktif.
        </p>
        <ul v-else class="space-y-2">
          <li
            v-for="transfer in inventory.data.active_transfers"
            :key="transfer.id"
            class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-custom-border/60 bg-white/50 px-3 py-2 text-xs"
          >
            <router-link
              :to="{ name: 'InventoryTransferDetail', params: { id: transfer.id } }"
              class="font-bold text-primary underline-offset-2 hover:underline"
            >
              {{ transfer.transfer_number }}
            </router-link>
            <span>
              {{ transfer.source_outlet_code }} → {{ transfer.destination_outlet_code }}
            </span>
            <span class="tabular-nums">{{ formatQty(transfer.total_qty) }}</span>
            <span
              v-if="ageBadgeLabel(transfer.is_critical_48h, transfer.is_overdue_24h)"
              class="rounded-full px-2 py-0.5 text-[10px] font-bold"
              :class="transfer.is_critical_48h ? 'bg-error/10 text-error' : 'bg-warning/15 text-warning'"
            >
              {{ ageBadgeLabel(transfer.is_critical_48h, transfer.is_overdue_24h) }}
            </span>
            <span v-if="canViewValuation" class="font-semibold tabular-nums">
              {{ formatMoney(transfer.value) }}
            </span>
          </li>
        </ul>
      </section>
    </template>

    <p
      v-if="currentMeta && !isLoading"
      class="text-[10px] text-text-secondary"
      data-testid="consolidated-meta-outlets"
    >
      {{ currentMeta.total_outlets }} outlet ·
      {{ periodLabel }}
      <span v-if="currentMeta.include_inactive">· termasuk outlet nonaktif</span>
    </p>
  </div>
</template>
