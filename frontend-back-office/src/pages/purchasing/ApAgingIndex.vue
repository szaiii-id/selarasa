<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { storeToRefs } from 'pinia';
import { useActiveOutletStore } from '@/shared/stores/activeOutletStore';
import { useApAgingStore } from '@/features/purchasing/stores/apAgingStore';
import { formatApiCurrency } from '@/features/inventory/shared/utils/inventoryNumber';
import {
  AP_BUCKET_LABELS,
  AP_BUCKET_ORDER,
  INVOICE_STATUS_CLASSES,
  INVOICE_STATUS_LABELS,
  formatDateID,
} from '@/features/purchasing/utils/purchasingDisplay';

const router = useRouter();
const outletStore = useActiveOutletStore();
const store = useApAgingStore();
const { report, isLoading, isExporting, errorMessage } = storeToRefs(store);
const { activeOutlet } = storeToRefs(outletStore);

const asOfDate = ref('');
const search = ref('');
const page = ref(1);
const notice = ref<string | null>(null);

const filterParams = computed(() => ({
  ...(asOfDate.value ? { as_of_date: asOfDate.value } : {}),
  ...(search.value.trim() ? { search: search.value.trim() } : {}),
}));

const load = async (): Promise<boolean> =>
  store.fetchReport({
    ...filterParams.value,
    page: page.value,
    per_page: 15,
  });

const applyFilters = (): void => {
  page.value = 1;
  void load();
};

const goPage = (next: number): void => {
  if (!report.value || next < 1 || next > report.value.meta.last_page) return;
  page.value = next;
  void load();
};

const exportCsv = async (): Promise<void> => {
  const ok = await store.exportCsv(filterParams.value);
  if (ok) notice.value = 'CSV AP Aging diunduh.';
};

const openInvoice = (invoiceId: number): void => {
  void router.push({ name: 'PurchasingInvoiceDetail', params: { id: invoiceId } });
};

onMounted(() => {
  void load();
});
</script>

<template>
  <div class="flex flex-col gap-5 pb-12">
    <header class="flex flex-wrap items-start justify-between gap-4 rounded-3xl border border-custom-border bg-surface p-6 shadow-sm">
      <div>
        <h1 class="text-2xl font-bold text-text-primary">AP Aging</h1>
        <p class="mt-1 text-sm text-text-secondary">
          Analisis utang usaha supplier berdasarkan tanggal jatuh tempo lokal outlet (unpaid &amp; partially paid).
        </p>
        <p class="mt-1 text-xs text-text-secondary">
          Outlet aktif: {{ activeOutlet ? `${activeOutlet.code} — ${activeOutlet.name}` : '—' }}
          <span v-if="report" class="ml-1">· Posisi per {{ formatDateID(report.as_of_date) }} ({{ report.timezone }})</span>
        </p>
      </div>
      <button
        type="button"
        data-testid="ap-aging-export"
        class="rounded-xl border border-custom-border bg-surface px-4 py-2.5 text-sm font-bold text-text-secondary disabled:opacity-50"
        :disabled="isExporting"
        @click="exportCsv"
      >
        {{ isExporting ? 'Mengekspor...' : 'Export CSV' }}
      </button>
    </header>

    <div
      v-if="errorMessage"
      role="alert"
      class="rounded-2xl border border-error/30 bg-error/5 p-4 text-xs font-semibold text-error"
    >
      {{ errorMessage }}
    </div>
    <p
      v-if="notice"
      role="status"
      data-testid="ap-aging-notice"
      class="rounded-2xl border border-success/20 bg-success/5 p-3 text-xs font-semibold text-success"
    >
      {{ notice }}
    </p>

    <section class="flex flex-wrap items-end gap-3 rounded-2xl border border-white/60 bg-white/40 p-4">
      <label class="text-[11px]">
        <span class="font-semibold text-text-secondary">Tanggal posisi (opsional)</span>
        <input
          v-model="asOfDate"
          type="date"
          data-testid="ap-aging-as-of"
          aria-label="Tanggal posisi AP Aging"
          class="mt-1 block rounded-xl border border-custom-border bg-surface px-3 py-1.5"
        />
      </label>
      <label class="min-w-52 flex-1 text-[11px]">
        <span class="font-semibold text-text-secondary">Cari invoice / supplier</span>
        <input
          v-model="search"
          aria-label="Cari AP Aging"
          class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-1.5"
          placeholder="Nomor invoice, kode atau nama supplier"
          @keyup.enter="applyFilters"
        />
      </label>
      <button
        type="button"
        data-testid="ap-aging-apply"
        class="rounded-xl bg-primary px-4 py-2 text-[11px] font-bold text-surface"
        @click="applyFilters"
      >
        Terapkan
      </button>
    </section>

    <p v-if="isLoading && !report" class="py-8 text-center text-xs text-text-secondary">Memuat AP Aging...</p>

    <template v-if="report">
      <section class="grid gap-3 md:grid-cols-3 xl:grid-cols-6">
        <div class="rounded-2xl border border-custom-border bg-surface p-4">
          <p class="text-[10px] font-bold uppercase tracking-wide text-text-disabled">Total Sisa Utang</p>
          <p class="mt-2 font-mono text-xl font-bold text-primary">
            {{ formatApiCurrency(report.totals.remaining_amount, 2) }}
          </p>
          <p class="mt-1 text-[11px] text-text-secondary">
            {{ report.totals.invoice_count }} invoice terbuka
          </p>
        </div>
        <div
          v-for="bucket in AP_BUCKET_ORDER"
          :key="bucket"
          :data-testid="`ap-aging-bucket-${bucket}`"
          class="rounded-2xl border border-custom-border bg-surface p-4"
        >
          <p class="text-[10px] font-bold uppercase tracking-wide text-text-disabled">
            {{ AP_BUCKET_LABELS[bucket] }}
          </p>
          <p class="mt-2 font-mono text-lg font-bold">
            {{ formatApiCurrency(report.buckets[bucket].remaining_amount, 2) }}
          </p>
          <p class="mt-1 text-[11px] text-text-secondary">
            {{ report.buckets[bucket].invoice_count }} invoice
          </p>
        </div>
      </section>

      <p v-if="isLoading" class="text-center text-xs text-text-secondary">Memperbarui data...</p>

      <section class="overflow-x-auto rounded-2xl border border-white/60 bg-white/40">
        <table class="w-full min-w-[1080px] text-left text-xs">
          <thead class="border-b border-custom-border bg-background/60 text-[9px] uppercase text-text-secondary">
            <tr>
              <th class="px-4 py-2">Invoice</th>
              <th class="px-4 py-2">Supplier</th>
              <th class="px-4 py-2">PO</th>
              <th class="px-4 py-2">Tgl Invoice</th>
              <th class="px-4 py-2">Jatuh Tempo</th>
              <th class="px-4 py-2 text-right">Hari Terlambat</th>
              <th class="px-4 py-2">Bucket</th>
              <th class="px-4 py-2">Status</th>
              <th class="px-4 py-2 text-right">Grand Total</th>
              <th class="px-4 py-2 text-right">Dibayar</th>
              <th class="px-4 py-2 text-right">Sisa</th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="report.data.length === 0">
              <td colspan="11" class="px-4 py-8 text-center text-text-secondary">
                Tidak ada utang supplier terbuka.
              </td>
            </tr>
            <tr
              v-for="row in report.data"
              :key="row.invoice_id"
              :data-testid="`ap-aging-row-${row.invoice_id}`"
              class="border-t border-custom-border/50"
            >
              <td class="px-4 py-2.5 font-mono font-bold">
                <button type="button" class="text-primary hover:underline" @click="openInvoice(row.invoice_id)">
                  {{ row.invoice_number }}
                </button>
              </td>
              <td class="px-4 py-2.5">
                <p class="font-semibold">{{ row.supplier_name }}</p>
                <p class="font-mono text-[10px] text-text-secondary">{{ row.supplier_code }}</p>
              </td>
              <td class="px-4 py-2.5 font-mono">{{ row.purchase_order_number }}</td>
              <td class="px-4 py-2.5">{{ formatDateID(row.invoice_date) }}</td>
              <td class="px-4 py-2.5">{{ formatDateID(row.due_date) }}</td>
              <td class="px-4 py-2.5 text-right font-mono">{{ row.days_overdue }}</td>
              <td class="px-4 py-2.5">{{ AP_BUCKET_LABELS[row.bucket] }}</td>
              <td class="px-4 py-2.5">
                <span
                  class="rounded-full px-2 py-0.5 text-[10px] font-bold"
                  :class="INVOICE_STATUS_CLASSES[row.status]"
                >
                  {{ INVOICE_STATUS_LABELS[row.status] }}
                </span>
              </td>
              <td class="px-4 py-2.5 text-right font-mono">{{ formatApiCurrency(row.grand_total, 2) }}</td>
              <td class="px-4 py-2.5 text-right font-mono">{{ formatApiCurrency(row.paid_amount, 2) }}</td>
              <td class="px-4 py-2.5 text-right font-mono font-bold">{{ formatApiCurrency(row.remaining_amount, 2) }}</td>
            </tr>
          </tbody>
        </table>
      </section>

      <div v-if="report.meta.last_page > 1" class="flex items-center justify-end gap-2 text-xs">
        <button
          type="button"
          class="rounded-lg border border-custom-border px-3 py-1 disabled:opacity-40"
          :disabled="report.meta.current_page <= 1"
          @click="goPage(report.meta.current_page - 1)"
        >
          Sebelumnya
        </button>
        <span>{{ report.meta.current_page }} / {{ report.meta.last_page }}</span>
        <button
          type="button"
          class="rounded-lg border border-custom-border px-3 py-1 disabled:opacity-40"
          :disabled="report.meta.current_page >= report.meta.last_page"
          @click="goPage(report.meta.current_page + 1)"
        >
          Berikutnya
        </button>
      </div>
    </template>
  </div>
</template>
