<script setup lang="ts">
defineOptions({ name: 'DashboardPage' });
import { computed, onMounted } from 'vue';
import { useAuthStore } from '@/shared/stores/authStore';
import { useReportStore } from '@/features/reports/stores/reportStore';
import ReportDateRangePicker from '@/features/reports/components/ReportDateRangePicker.vue';
import TrendChart from '@/features/reports/components/TrendChart.vue';
import { formatDelta, formatPercent, formatReportMoney } from '@/features/reports/utils/format';
import type { ReportFilters } from '@shared/types/report';

const authStore = useAuthStore();
const reportStore = useReportStore();

const isInventory = computed(() => authStore.user?.role === 'inventory');
const dashboard = computed(() => reportStore.dashboard);
const overview = computed(() => reportStore.inventoryOverview);

const load = async (): Promise<void> => {
  if (isInventory.value) {
    await reportStore.loadInventoryOverview();
    return;
  }

  await reportStore.loadDashboard(reportStore.filters);
};

onMounted(load);

const applyRange = (filters: ReportFilters): void => {
  reportStore.setFilters(filters);
  void load();
};

const kpiCards = computed(() => {
  const report = dashboard.value;
  if (!report) return [];

  const delta = report.delta_percent;

  return [
    { label: 'Grand Total', value: formatReportMoney(report.kpi.grand_total), delta: delta.grand_total },
    { label: 'Pendapatan Bersih', value: formatReportMoney(report.kpi.net_proceeds), delta: delta.net_proceeds },
    { label: 'Gross Margin', value: formatPercent(report.kpi.gross_margin_percent), delta: delta.gross_margin_percent },
    { label: 'Jumlah Order', value: String(report.kpi.completed_order_count), delta: delta.completed_order_count },
    { label: 'Rata-rata Order', value: formatReportMoney(report.kpi.aov), delta: delta.aov },
    { label: 'Selisih Kas Shift', value: formatReportMoney(report.cash_summary.total_variance), delta: null },
  ];
});

const alerts = computed(() => {
  const data = dashboard.value?.alerts;
  if (!data) return [];

  return [
    { label: 'Order HPP belum lengkap', value: data.uncosted_orders_count, tone: 'warning' },
    { label: 'Void pasca-tutup hari ini', value: data.post_close_voids_today_count, tone: 'warning' },
    { label: 'Shift menunggu hitung fisik', value: data.pending_count_shifts, tone: 'warning' },
    { label: 'Shift selisih tanpa catatan', value: data.unnoted_variance_shifts, tone: 'warning' },
    { label: 'Bahan stok menipis', value: data.low_stock_materials_count, tone: 'error' },
  ];
});
</script>

<template>
  <div class="space-y-5">
    <header class="flex flex-wrap items-end justify-between gap-3">
      <div>
        <h1 class="text-2xl font-black tracking-tight">Dashboard</h1>
        <p class="mt-1 text-xs text-text-secondary">
          Selamat datang kembali, <span class="font-bold capitalize">{{ authStore.user?.name || 'Admin' }}</span>.
        </p>
      </div>

      <ReportDateRangePicker
        v-if="!isInventory"
        :filters="reportStore.filters"
        :is-loading="reportStore.isLoading"
        @change="applyRange"
      />
    </header>

    <p v-if="reportStore.errorMessage" class="rounded-2xl border border-error/30 bg-error/5 p-4 text-sm font-semibold text-error">
      {{ reportStore.errorMessage }}
      <button type="button" class="ml-2 underline" @click="load">Muat Ulang</button>
    </p>

    <p v-if="reportStore.isLoading" class="py-10 text-center text-sm text-text-secondary">Memuat data...</p>

    <!-- ========================================== -->
    <!-- WAREHOUSE DASHBOARD (inventory)              -->
    <!-- ========================================== -->
    <template v-else-if="isInventory">
      <section v-if="overview" class="grid grid-cols-2 gap-4 lg:grid-cols-4">
        <div class="rounded-2xl border border-white/60 bg-white/40 p-5 shadow-sm">
          <p class="text-[10px] font-bold uppercase tracking-wider text-text-secondary">Bahan Aktif</p>
          <p class="mt-1 text-2xl font-black text-primary">{{ overview.active_raw_materials_count }}</p>
        </div>
        <div class="rounded-2xl border border-white/60 bg-white/40 p-5 shadow-sm">
          <p class="text-[10px] font-bold uppercase tracking-wider text-text-secondary">Stok Menipis</p>
          <p class="mt-1 text-2xl font-black text-warning">{{ overview.low_stock_count }}</p>
        </div>
        <div class="rounded-2xl border border-white/60 bg-white/40 p-5 shadow-sm">
          <p class="text-[10px] font-bold uppercase tracking-wider text-text-secondary">Produk Aktif</p>
          <p class="mt-1 text-2xl font-black text-primary">{{ overview.active_products_count }}</p>
        </div>
        <div class="rounded-2xl border border-white/60 bg-white/40 p-5 shadow-sm">
          <p class="text-[10px] font-bold uppercase tracking-wider text-text-secondary">Varian Aktif</p>
          <p class="mt-1 text-2xl font-black text-primary">{{ overview.active_variants_count }}</p>
        </div>
      </section>

      <section v-if="overview" class="grid gap-4 lg:grid-cols-2">
        <div class="rounded-2xl border border-white/60 bg-white/40 p-5 shadow-sm">
          <div class="mb-3 flex items-center justify-between">
            <h2 class="text-sm font-bold">Bahan Stok Menipis</h2>
            <RouterLink to="/inventory/stock-movements" class="text-[11px] font-semibold text-primary">Mutasi Stok →</RouterLink>
          </div>
          <p v-if="overview.low_stock_materials.length === 0" class="text-xs text-text-secondary">Semua bahan di atas minimum.</p>
          <ul v-else class="space-y-2 text-xs">
            <li v-for="material in overview.low_stock_materials" :key="material.raw_material_id" class="flex justify-between gap-2 rounded-xl bg-background/60 px-3 py-2">
              <span class="font-semibold">{{ material.name }}</span>
              <span class="tabular-nums text-warning">{{ material.stock_qty }} / min {{ material.minimum_stock }} {{ material.unit_code }}</span>
            </li>
          </ul>
        </div>

        <div class="rounded-2xl border border-white/60 bg-white/40 p-5 shadow-sm">
          <h2 class="mb-3 text-sm font-bold">Mutasi Stok Hari Ini</h2>
          <ul class="grid grid-cols-2 gap-2 text-xs">
            <li v-for="(count, type) in overview.movements_today_counts" :key="type" class="flex justify-between rounded-xl bg-background/60 px-3 py-2">
              <span class="text-text-secondary">{{ type }}</span>
              <span class="font-bold tabular-nums">{{ count }}</span>
            </li>
          </ul>
        </div>
      </section>
    </template>

    <!-- ========================================== -->
    <!-- FINANCIAL DASHBOARD (admin/manager)          -->
    <!-- ========================================== -->
    <template v-else-if="dashboard">
      <section class="grid grid-cols-2 gap-4 lg:grid-cols-3 xl:grid-cols-6">
        <div v-for="card in kpiCards" :key="card.label" class="rounded-2xl border border-white/60 bg-white/40 p-4 shadow-sm">
          <p class="text-[10px] font-bold uppercase tracking-wider text-text-secondary">{{ card.label }}</p>
          <p class="mt-1 text-lg font-black tabular-nums">{{ card.value }}</p>
          <p class="text-[10px] text-text-secondary">
            <template v-if="card.delta !== null">vs periode lalu: <span :class="Number(card.delta) < 0 ? 'text-error' : 'text-success'">{{ formatDelta(card.delta) }}</span></template>
            <template v-else>-</template>
          </p>
        </div>
      </section>

      <section class="flex flex-wrap gap-2">
        <span
          v-for="alert in alerts"
          :key="alert.label"
          class="rounded-full border px-3 py-1 text-[10px] font-semibold"
          :class="alert.tone === 'error' ? 'border-error/30 bg-error/5 text-error' : 'border-warning/30 bg-warning/5 text-warning'"
        >
          {{ alert.label }}: {{ alert.value }}
        </span>
      </section>

      <section class="rounded-2xl border border-white/60 bg-white/40 p-5 shadow-sm">
        <div class="mb-3 flex items-center justify-between">
          <h2 class="text-sm font-bold">Tren Penjualan</h2>
          <span class="text-[10px] text-text-secondary">{{ dashboard.period.date_from }} s.d. {{ dashboard.period.date_to }} · {{ dashboard.period.timezone }}</span>
        </div>
        <TrendChart :points="dashboard.trend" />
      </section>

      <div class="grid gap-4 xl:grid-cols-2">
        <section class="rounded-2xl border border-white/60 bg-white/40 p-5 shadow-sm">
          <div class="mb-3 flex items-center justify-between">
            <h2 class="text-sm font-bold">Per Kanal</h2>
            <RouterLink to="/reports" class="text-[11px] font-semibold text-primary">Laporan →</RouterLink>
          </div>
          <table class="w-full text-left text-[11px]">
            <thead class="text-[9px] uppercase text-text-secondary">
              <tr><th class="py-1">Kanal</th><th class="text-right">Order</th><th class="text-right">Omzet</th><th class="text-right">Komisi</th><th class="text-right">Food Cost</th></tr>
            </thead>
            <tbody>
              <tr v-for="channel in dashboard.by_channel" :key="channel.channel_code" class="border-t border-custom-border/50">
                <td class="py-1.5 font-semibold">{{ channel.channel_name }}</td>
                <td class="text-right tabular-nums">{{ channel.order_count }}</td>
                <td class="text-right tabular-nums">{{ formatReportMoney(channel.grand_total) }}</td>
                <td class="text-right tabular-nums">{{ formatReportMoney(channel.commission_amount) }}</td>
                <td class="text-right tabular-nums">{{ formatPercent(channel.food_cost_percent) }}</td>
              </tr>
            </tbody>
          </table>
        </section>

        <section class="rounded-2xl border border-white/60 bg-white/40 p-5 shadow-sm">
          <h2 class="mb-3 text-sm font-bold">Produk Terlaris</h2>
          <p v-if="dashboard.top_variants.length === 0" class="text-xs text-text-secondary">Belum ada penjualan.</p>
          <ol v-else class="space-y-2 text-xs">
            <li v-for="(variant, index) in dashboard.top_variants" :key="variant.product_variant_id" class="flex items-center justify-between gap-2 rounded-xl bg-background/60 px-3 py-2">
              <span class="font-semibold">{{ index + 1 }}. {{ variant.product_name }} · {{ variant.variant_name }}</span>
              <span class="tabular-nums">{{ variant.quantity }}× · {{ formatReportMoney(variant.subtotal) }}</span>
            </li>
          </ol>
        </section>
      </div>

      <section class="rounded-2xl border border-white/60 bg-white/40 p-5 text-xs shadow-sm">
        <h2 class="mb-2 text-sm font-bold">Kas Shift</h2>
        <div class="flex flex-wrap gap-4 text-text-secondary">
          <span>Reconciled: <strong class="text-text-primary">{{ dashboard.cash_summary.reconciled_shift_count }}</strong></span>
          <span>Seimbang: <strong class="text-success">{{ dashboard.cash_summary.balanced_count }}</strong></span>
          <span>Kurang: <strong class="text-error">{{ dashboard.cash_summary.short_count }}</strong></span>
          <span>Lebih: <strong class="text-warning">{{ dashboard.cash_summary.over_count }}</strong></span>
          <span>Total selisih: <strong class="text-text-primary tabular-nums">{{ formatReportMoney(dashboard.cash_summary.total_variance) }}</strong></span>
          <span>Pending count: <strong>{{ dashboard.cash_summary.excluded_shift_counts.pending_count }}</strong></span>
          <span>Legacy: <strong>{{ dashboard.cash_summary.excluded_shift_counts.legacy_unreconciled }}</strong></span>
        </div>
      </section>
    </template>
  </div>
</template>
