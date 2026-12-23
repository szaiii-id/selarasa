<script setup lang="ts">
import { onMounted, ref, watch } from 'vue';
import { useReportStore } from '@/features/reports/stores/reportStore';
import ReportDateRangePicker from '@/features/reports/components/ReportDateRangePicker.vue';
import TrendChart from '@/features/reports/components/TrendChart.vue';
import { formatPercent, formatReportMoney } from '@/features/reports/utils/format';
import type { ReportFilters } from '@shared/types/report';

type Tab = 'sales' | 'products' | 'shifts';

const store = useReportStore();

const activeTab = ref<Tab>('sales');
const search = ref('');
const groupBy = ref<'variant' | 'product'>('variant');
const sortBy = ref<'quantity' | 'subtotal' | 'gross_margin'>('quantity');

const load = async (page = 1): Promise<void> => {
  if (activeTab.value === 'sales') {
    await store.loadSales();
    return;
  }

  if (activeTab.value === 'products') {
    await store.loadProducts({
      ...store.filters,
      group_by: groupBy.value,
      sort_by: sortBy.value,
      search: search.value.trim() || undefined,
      page,
    });
    return;
  }

  await store.loadShifts({ ...store.filters, page });
};

onMounted(() => {
  void load();
});

watch(activeTab, () => {
  void load();
});

const applyRange = (filters: ReportFilters): void => {
  store.setFilters(filters);
  void load();
};

const tabs: Array<{ value: Tab; label: string }> = [
  { value: 'sales', label: 'Penjualan & Kanal' },
  { value: 'products', label: 'Produk & Margin' },
  { value: 'shifts', label: 'Rekap Kas Shift' },
];
</script>

<template>
  <div class="space-y-5">
    <header class="flex flex-wrap items-end justify-between gap-3">
      <div>
        <h1 class="text-2xl font-black tracking-tight">Laporan</h1>
        <p class="mt-1 text-xs text-text-secondary">Penjualan, margin produk, dan rekap kas shift.</p>
      </div>

      <ReportDateRangePicker
        :filters="store.filters"
        :is-loading="store.isLoading"
        @change="applyRange"
      />
    </header>

    <nav class="flex flex-wrap gap-2">
      <button
        v-for="tab in tabs"
        :key="tab.value"
        type="button"
        class="rounded-xl border px-4 py-2 text-xs font-semibold transition"
        :class="activeTab === tab.value
          ? 'border-primary bg-primary/10 text-primary'
          : 'border-custom-border text-text-secondary hover:bg-white/60'"
        @click="activeTab = tab.value"
      >
        {{ tab.label }}
      </button>

      <button
        type="button"
        class="ml-auto rounded-xl border border-custom-border px-4 py-2 text-xs font-semibold hover:bg-white/60"
        @click="store.exportCsv(activeTab)"
      >
        Ekspor CSV
      </button>
    </nav>

    <p v-if="store.errorMessage" class="rounded-2xl border border-error/30 bg-error/5 p-4 text-sm font-semibold text-error">
      {{ store.errorMessage }}
    </p>

    <p v-if="store.isLoading" class="py-10 text-center text-sm text-text-secondary">Memuat laporan...</p>

    <!-- ========================================== -->
    <!-- SALES                                       -->
    <!-- ========================================== -->
    <template v-else-if="activeTab === 'sales' && store.sales">
      <section class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <div class="rounded-2xl border border-white/60 bg-white/40 p-4">
          <p class="text-[10px] font-bold uppercase text-text-secondary">Grand Total</p>
          <p class="text-lg font-black tabular-nums">{{ formatReportMoney(store.sales.summary.grand_total) }}</p>
        </div>
        <div class="rounded-2xl border border-white/60 bg-white/40 p-4">
          <p class="text-[10px] font-bold uppercase text-text-secondary">Pendapatan Bersih</p>
          <p class="text-lg font-black tabular-nums">{{ formatReportMoney(store.sales.summary.net_proceeds) }}</p>
        </div>
        <div class="rounded-2xl border border-white/60 bg-white/40 p-4">
          <p class="text-[10px] font-bold uppercase text-text-secondary">Komisi Kanal</p>
          <p class="text-lg font-black tabular-nums">{{ formatReportMoney(store.sales.summary.commission_amount) }}</p>
        </div>
        <div class="rounded-2xl border border-white/60 bg-white/40 p-4">
          <p class="text-[10px] font-bold uppercase text-text-secondary">Estimasi Payout</p>
          <p class="text-lg font-black tabular-nums">{{ formatReportMoney(store.sales.summary.merchant_payout_estimate) }}</p>
        </div>
        <div class="rounded-2xl border border-white/60 bg-white/40 p-4">
          <p class="text-[10px] font-bold uppercase text-text-secondary">Food Cost</p>
          <p class="text-lg font-black tabular-nums">{{ formatPercent(store.sales.summary.food_cost_percent) }}</p>
        </div>
        <div class="rounded-2xl border border-white/60 bg-white/40 p-4">
          <p class="text-[10px] font-bold uppercase text-text-secondary">Gross Margin</p>
          <p class="text-lg font-black tabular-nums">{{ formatPercent(store.sales.summary.gross_margin_percent) }}</p>
        </div>
        <div class="rounded-2xl border border-white/60 bg-white/40 p-4">
          <p class="text-[10px] font-bold uppercase text-text-secondary">Cakupan HPP</p>
          <p class="text-lg font-black tabular-nums">{{ formatPercent(store.sales.summary.hpp_coverage_percent) }}</p>
          <p class="text-[10px] text-text-secondary">{{ store.sales.summary.costed_order_count }}/{{ store.sales.summary.completed_order_count }} order</p>
        </div>
        <div class="rounded-2xl border border-white/60 bg-white/40 p-4">
          <p class="text-[10px] font-bold uppercase text-text-secondary">Pembulatan Tunai</p>
          <p class="text-lg font-black tabular-nums">{{ formatReportMoney(store.sales.summary.rounding_total ?? '0.00') }}</p>
        </div>
        <div class="rounded-2xl border border-white/60 bg-white/40 p-4">
          <p class="text-[10px] font-bold uppercase text-text-secondary">Void Rate</p>
          <p class="text-lg font-black tabular-nums">{{ formatPercent(store.sales.summary.void_rate_percent) }}</p>
          <p class="text-[10px] text-text-secondary" title="Cohort berbasis completed_at, bisa berubah saat void terjadi kemudian">
            {{ store.sales.summary.voided_cohort_count }} order void
          </p>
        </div>
      </section>

      <section class="rounded-2xl border border-white/60 bg-white/40 p-5">
        <h2 class="mb-3 text-sm font-bold">Tren Penjualan</h2>
        <TrendChart :points="store.sales.trend" />
      </section>

      <div class="grid gap-4 xl:grid-cols-2">
        <section class="rounded-2xl border border-white/60 bg-white/40 p-5">
          <h2 class="mb-3 text-sm font-bold">Per Kanal</h2>
          <table class="w-full text-left text-[11px]">
            <thead class="text-[9px] uppercase text-text-secondary">
              <tr><th class="py-1">Kanal</th><th class="text-right">Order</th><th class="text-right">Omzet</th><th class="text-right">Komisi</th><th class="text-right">Bersih</th><th class="text-right">Food Cost</th></tr>
            </thead>
            <tbody>
              <tr v-for="channel in store.sales.by_channel" :key="channel.channel_code" class="border-t border-custom-border/50">
                <td class="py-1.5 font-semibold">{{ channel.channel_name }}</td>
                <td class="text-right tabular-nums">{{ channel.order_count }}</td>
                <td class="text-right tabular-nums">{{ formatReportMoney(channel.grand_total) }}</td>
                <td class="text-right tabular-nums">{{ formatReportMoney(channel.commission_amount) }}</td>
                <td class="text-right tabular-nums">{{ formatReportMoney(channel.net_proceeds) }}</td>
                <td class="text-right tabular-nums">{{ formatPercent(channel.food_cost_percent) }}</td>
              </tr>
            </tbody>
          </table>
        </section>

        <section class="rounded-2xl border border-white/60 bg-white/40 p-5">
          <h2 class="mb-3 text-sm font-bold">Metode Bayar & Koreksi</h2>
          <table class="w-full text-left text-[11px]">
            <thead class="text-[9px] uppercase text-text-secondary">
              <tr><th class="py-1">Metode</th><th class="text-right">Order</th><th class="text-right">Nominal</th><th class="text-right">Diterima</th><th class="text-right">Kembalian</th></tr>
            </thead>
            <tbody>
              <tr v-for="payment in store.sales.by_payment_method" :key="payment.payment_method" class="border-t border-custom-border/50">
                <td class="py-1.5 font-semibold uppercase">{{ payment.payment_method }}</td>
                <td class="text-right tabular-nums">{{ payment.tender_count }}</td>
                <td class="text-right tabular-nums">{{ formatReportMoney(payment.amount_total) }}</td>
                <td class="text-right tabular-nums">{{ formatReportMoney(payment.cash_received) }}</td>
                <td class="text-right tabular-nums">{{ formatReportMoney(payment.change_amount) }}</td>
              </tr>
            </tbody>
          </table>

          <div class="mt-4 rounded-xl bg-background/60 p-3 text-[11px]">
            <p class="font-bold">Void Pasca-Tutup</p>
            <p class="text-text-secondary">
              {{ store.sales.post_close_void_activity.void_count }} order ·
              tunai {{ formatReportMoney(store.sales.post_close_void_activity.cash_total) }} ·
              aggregator {{ formatReportMoney(store.sales.post_close_void_activity.aggregator_total) }}
            </p>
          </div>
        </section>
      </div>
    </template>

    <!-- ========================================== -->
    <!-- PRODUCTS                                    -->
    <!-- ========================================== -->
    <template v-else-if="activeTab === 'products' && store.products">
      <section class="flex flex-wrap items-end gap-2 rounded-2xl border border-white/60 bg-white/40 p-4">
        <label class="text-[11px]">
          <span class="font-semibold">Kelompok</span>
          <select v-model="groupBy" class="mt-1 block rounded-xl border border-custom-border bg-surface px-3 py-1.5">
            <option value="variant">Per Varian</option>
            <option value="product">Per Produk</option>
          </select>
        </label>
        <label class="text-[11px]">
          <span class="font-semibold">Urutkan</span>
          <select v-model="sortBy" class="mt-1 block rounded-xl border border-custom-border bg-surface px-3 py-1.5">
            <option value="quantity">Terjual</option>
            <option value="subtotal">Omzet</option>
            <option value="gross_margin">Margin</option>
          </select>
        </label>
        <label class="min-w-48 flex-1 text-[11px]">
          <span class="font-semibold">Cari</span>
          <input v-model="search" class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-1.5" placeholder="Nama produk, varian, SKU" />
        </label>
        <button type="button" class="rounded-xl bg-primary px-4 py-2 text-[11px] font-bold text-surface" @click="load()">
          Terapkan
        </button>
      </section>

      <section class="overflow-x-auto rounded-2xl border border-white/60 bg-white/40">
        <table class="w-full min-w-[900px] text-left text-[11px]">
          <thead class="border-b border-custom-border bg-background/60 text-[9px] uppercase text-text-secondary">
            <tr>
              <th class="px-4 py-2">Produk</th>
              <th class="px-4 py-2 text-right">Terjual</th>
              <th class="px-4 py-2 text-right">Omzet</th>
              <th class="px-4 py-2 text-right">HPP</th>
              <th class="px-4 py-2 text-right">Food Cost</th>
              <th class="px-4 py-2 text-right">Margin</th>
              <th class="px-4 py-2 text-right">Cakupan HPP</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in store.products.data" :key="`${row.group_by}-${row.group_id}`" class="border-b border-custom-border/40 last:border-0">
              <td class="px-4 py-2">
                <p class="font-semibold">{{ row.product_name }}<template v-if="row.variant_name"> · {{ row.variant_name }}</template></p>
                <p class="text-[9px] text-text-secondary">{{ row.sku ?? '-' }}</p>
              </td>
              <td class="px-4 py-2 text-right tabular-nums">{{ row.quantity }}</td>
              <td class="px-4 py-2 text-right tabular-nums">{{ formatReportMoney(row.subtotal) }}</td>
              <td class="px-4 py-2 text-right tabular-nums">{{ formatReportMoney(row.costed_total_hpp) }}</td>
              <td class="px-4 py-2 text-right tabular-nums">{{ formatPercent(row.food_cost_percent) }}</td>
              <td class="px-4 py-2 text-right tabular-nums">{{ formatReportMoney(row.gross_margin_amount) }}</td>
              <td class="px-4 py-2 text-right">
                <span
                  class="rounded-full px-2 py-0.5 text-[9px] font-bold"
                  :class="row.uncosted_line_count > 0 ? 'bg-warning/10 text-warning' : 'bg-success/10 text-success'"
                >
                  {{ formatPercent(row.hpp_coverage_percent) }}
                  <template v-if="row.uncosted_line_count > 0"> · HPP Belum Lengkap</template>
                </span>
              </td>
            </tr>
          </tbody>
        </table>
      </section>

      <div class="flex items-center justify-between text-[11px] text-text-secondary">
        <span>Halaman {{ store.products.meta.current_page }} dari {{ store.products.meta.last_page }} · {{ store.products.meta.total }} baris</span>
        <div class="flex gap-2">
          <button type="button" class="rounded-lg border border-custom-border px-3 py-1.5 disabled:opacity-40" :disabled="store.products.meta.current_page <= 1" @click="load(store.products.meta.current_page - 1)">Sebelumnya</button>
          <button type="button" class="rounded-lg border border-custom-border px-3 py-1.5 disabled:opacity-40" :disabled="store.products.meta.current_page >= store.products.meta.last_page" @click="load(store.products.meta.current_page + 1)">Berikutnya</button>
        </div>
      </div>
    </template>

    <!-- ========================================== -->
    <!-- SHIFTS                                      -->
    <!-- ========================================== -->
    <template v-else-if="activeTab === 'shifts' && store.shifts">
      <section class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <div class="rounded-2xl border border-white/60 bg-white/40 p-4">
          <p class="text-[10px] font-bold uppercase text-text-secondary">Shift Direkonsiliasi</p>
          <p class="text-lg font-black">{{ store.shifts.summary.reconciled_count }}</p>
        </div>
        <div class="rounded-2xl border border-white/60 bg-white/40 p-4">
          <p class="text-[10px] font-bold uppercase text-text-secondary">Total Selisih</p>
          <p class="text-lg font-black tabular-nums">{{ formatReportMoney(store.shifts.summary.total_variance) }}</p>
        </div>
        <div class="rounded-2xl border border-white/60 bg-white/40 p-4">
          <p class="text-[10px] font-bold uppercase text-text-secondary">Kurang / Lebih</p>
          <p class="text-lg font-black"><span class="text-error">{{ store.shifts.summary.short_count }}</span> / <span class="text-warning">{{ store.shifts.summary.over_count }}</span></p>
        </div>
        <div class="rounded-2xl border border-white/60 bg-white/40 p-4">
          <p class="text-[10px] font-bold uppercase text-text-secondary">Dikecualikan</p>
          <p class="text-[11px] text-text-secondary">
            Pending: {{ store.shifts.summary.excluded_shift_counts.pending_count }} ·
            Legacy: {{ store.shifts.summary.excluded_shift_counts.legacy_unreconciled }} ·
            Open: {{ store.shifts.summary.excluded_shift_counts.open }}
          </p>
        </div>
      </section>

      <section class="overflow-x-auto rounded-2xl border border-white/60 bg-white/40">
        <table class="w-full min-w-[1000px] text-left text-[11px]">
          <thead class="border-b border-custom-border bg-background/60 text-[9px] uppercase text-text-secondary">
            <tr>
              <th class="px-4 py-2">Shift</th><th class="px-4 py-2">Kasir</th>
              <th class="px-4 py-2 text-right">Opening</th><th class="px-4 py-2 text-right">Tunai</th>
              <th class="px-4 py-2 text-right">Masuk</th><th class="px-4 py-2 text-right">Keluar</th>
              <th class="px-4 py-2 text-right">Expected</th><th class="px-4 py-2 text-right">Fisik</th>
              <th class="px-4 py-2 text-right">Selisih</th><th class="px-4 py-2 text-right">Void Pasca</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in store.shifts.data" :key="row.reconciliation_id" class="border-b border-custom-border/40 last:border-0">
              <td class="px-4 py-2 font-semibold">#{{ row.shift_id }}<p class="text-[9px] text-text-secondary">{{ row.reconciliation_type }}</p></td>
              <td class="px-4 py-2">{{ row.cashier_name }}</td>
              <td class="px-4 py-2 text-right tabular-nums">{{ formatReportMoney(row.opening_balance) }}</td>
              <td class="px-4 py-2 text-right tabular-nums">{{ formatReportMoney(row.cash_sales_gross) }}</td>
              <td class="px-4 py-2 text-right tabular-nums">{{ formatReportMoney(row.cash_in_total) }}</td>
              <td class="px-4 py-2 text-right tabular-nums">{{ formatReportMoney(row.cash_out_total) }}</td>
              <td class="px-4 py-2 text-right tabular-nums">{{ formatReportMoney(row.expected_balance) }}</td>
              <td class="px-4 py-2 text-right tabular-nums">{{ formatReportMoney(row.closing_balance) }}</td>
              <td class="px-4 py-2 text-right font-bold tabular-nums" :class="row.variance_status === 'short' ? 'text-error' : row.variance_status === 'over' ? 'text-warning' : 'text-success'">
                {{ formatReportMoney(row.variance) }}
              </td>
              <td class="px-4 py-2 text-right tabular-nums">{{ formatReportMoney(row.post_close_void_total) }}</td>
            </tr>
          </tbody>
        </table>
      </section>

      <div class="flex items-center justify-between text-[11px] text-text-secondary">
        <span>Halaman {{ store.shifts.meta.current_page }} dari {{ store.shifts.meta.last_page }} · {{ store.shifts.meta.total }} shift</span>
        <div class="flex gap-2">
          <button type="button" class="rounded-lg border border-custom-border px-3 py-1.5 disabled:opacity-40" :disabled="store.shifts.meta.current_page <= 1" @click="load(store.shifts.meta.current_page - 1)">Sebelumnya</button>
          <button type="button" class="rounded-lg border border-custom-border px-3 py-1.5 disabled:opacity-40" :disabled="store.shifts.meta.current_page >= store.shifts.meta.last_page" @click="load(store.shifts.meta.current_page + 1)">Berikutnya</button>
        </div>
      </div>
    </template>
  </div>
</template>
