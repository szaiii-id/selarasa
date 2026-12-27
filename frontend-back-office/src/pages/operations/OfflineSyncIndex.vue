<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { storeToRefs } from 'pinia';
import { useActiveOutletStore } from '@/shared/stores/activeOutletStore';
import { useOfflineSyncStore } from '@/features/offline-sync/stores/offlineSyncStore';
import {
  ISSUE_SEVERITY_CLASSES,
  ISSUE_SEVERITY_LABELS,
  ISSUE_STATUS_CLASSES,
  ISSUE_STATUS_LABELS,
  ISSUE_TYPE_LABELS,
  formatOfflineDateTime,
  formatOfflineRupiah,
} from '@/features/offline-sync/utils/offlineSyncDisplay';
import type {
  OfflineIssueType,
  OfflineSyncIssue,
} from '@/features/offline-sync/types/offlineSync';

type TabKey = 'issues' | 'devices';

const outletStore = useActiveOutletStore();
const store = useOfflineSyncStore();
const { activeOutlet, activeOutletId } = storeToRefs(outletStore);
const {
  devices,
  issues,
  meta,
  openNeedsReview,
  isLoading,
  isSaving,
  errorMessage,
  validationText,
  notice,
} = storeToRefs(store);

const activeTab = ref<TabKey>('issues');
const page = ref(1);
const perPage = 20;
const filters = reactive({
  status: 'open',
  severity: '',
  issue_type: '',
  date_from: '',
  date_to: '',
});

const selectedIssue = ref<OfflineSyncIssue | null>(null);
const resolutionNote = ref('');
const detailError = ref<string | null>(null);

const issueTypeOptions = Object.entries(ISSUE_TYPE_LABELS) as Array<[OfflineIssueType, string]>;

const issueQuery = () => {
  const params: {
    page: number;
    per_page: number;
    status?: string;
    severity?: string;
    issue_type?: string;
    date_from?: string;
    date_to?: string;
  } = { page: page.value, per_page: perPage };

  if (filters.status.trim() !== '') params.status = filters.status;
  if (filters.severity.trim() !== '') params.severity = filters.severity;
  if (filters.issue_type.trim() !== '') params.issue_type = filters.issue_type;
  if (filters.date_from !== '') params.date_from = filters.date_from;
  if (filters.date_to !== '') params.date_to = filters.date_to;

  return params;
};

const loadIssues = async (preserveFeedback = false): Promise<void> => {
  await store.fetchIssues(issueQuery(), preserveFeedback);
};

const loadActiveTab = async (): Promise<void> => {
  if (activeTab.value === 'issues') {
    await loadIssues();
    return;
  }

  await store.fetchDevices();
};

const selectTab = async (tab: TabKey): Promise<void> => {
  if (activeTab.value === tab) return;
  activeTab.value = tab;
  selectedIssue.value = null;
  resolutionNote.value = '';
  detailError.value = null;
  await loadActiveTab();
};

const applyFilters = async (): Promise<void> => {
  page.value = 1;
  await loadIssues();
};

const resetFilters = async (): Promise<void> => {
  filters.status = 'open';
  filters.severity = '';
  filters.issue_type = '';
  filters.date_from = '';
  filters.date_to = '';
  page.value = 1;
  await loadIssues();
};

const goPage = async (next: number): Promise<void> => {
  if (next < 1 || next > meta.value.last_page) return;
  page.value = next;
  await loadIssues();
};

const openDetail = (issue: OfflineSyncIssue): void => {
  store.clearFeedback();
  selectedIssue.value = issue;
  resolutionNote.value = '';
  detailError.value = null;
};

const closeDetail = (): void => {
  selectedIssue.value = null;
  resolutionNote.value = '';
  detailError.value = null;
};

const detailItems = computed<Array<Record<string, unknown>>>(() => {
  const raw = selectedIssue.value?.details?.items;
  if (!Array.isArray(raw)) return [];
  return raw.filter(
    (item): item is Record<string, unknown> =>
      typeof item === 'object' && item !== null && !Array.isArray(item),
  );
});

const prettyDetails = computed(() =>
  JSON.stringify(selectedIssue.value?.details ?? {}, null, 2),
);

const detailRawMaterials = computed<Array<number>>(() => {
  const raw = selectedIssue.value?.details?.raw_material_ids;
  if (!Array.isArray(raw)) return [];
  return raw.map((value) => Number(value)).filter((value) => Number.isFinite(value));
});

const orderLink = computed(() => {
  const order = selectedIssue.value?.order;
  if (order === null || order === undefined) return '/orders';
  return `/orders?search=${encodeURIComponent(order.order_number)}`;
});

const retryStockDeduction = async (): Promise<void> => {
  if (selectedIssue.value === null || isSaving.value) return;
  detailError.value = null;
  const result = await store.retryStockDeduction(selectedIssue.value.id);

  if (result === null) {
    detailError.value = store.errorMessage ?? 'Gagal memotong ulang stok.';
    return;
  }

  selectedIssue.value = result.data.issue;
  await loadIssues(true);
};

const resolveIssue = async (): Promise<void> => {
  if (selectedIssue.value === null || isSaving.value) return;
  detailError.value = null;
  const result = await store.resolveIssue(selectedIssue.value.id, resolutionNote.value);

  if (result === null) {
    detailError.value = store.errorMessage ?? 'Gagal menandai issue selesai.';
    return;
  }

  selectedIssue.value = result.data.issue;
  resolutionNote.value = '';
  await loadIssues(true);
};

const deactivateDevice = async (id: number): Promise<void> => {
  if (isSaving.value) return;
  await store.deactivateDevice(id);
};

onMounted(() => {
  void loadActiveTab();
});

watch(activeOutletId, () => {
  page.value = 1;
  closeDetail();
  store.clearFeedback();
  void loadActiveTab();
});
</script>

<template>
  <div class="flex flex-col gap-5 pb-12">
    <header class="flex flex-wrap items-start justify-between gap-4 rounded-3xl border border-custom-border bg-surface p-6 shadow-sm">
      <div>
        <h1 class="text-2xl font-bold text-text-primary">Sinkronisasi Offline</h1>
        <p class="mt-1 text-sm text-text-secondary">
          Tindak lanjuti order offline yang tertunda dan kelola perangkat kasir.
        </p>
        <p class="mt-1 text-xs text-text-secondary">
          Outlet aktif: {{ activeOutlet ? `${activeOutlet.code} — ${activeOutlet.name}` : '—' }}
        </p>
      </div>
      <div class="flex flex-wrap items-center gap-2">
        <span
          data-testid="offline-sync-open-count"
          class="rounded-full border border-warning/30 bg-warning/10 px-3 py-1.5 text-xs font-bold text-warning"
        >
          Perlu review: {{ openNeedsReview }}
        </span>
        <button
          type="button"
          data-testid="offline-sync-refresh"
          class="rounded-xl border border-custom-border px-4 py-2 text-xs font-semibold text-text-secondary disabled:opacity-50"
          :disabled="isLoading"
          @click="loadActiveTab"
        >
          {{ isLoading ? 'Memuat...' : 'Refresh' }}
        </button>
      </div>
    </header>

    <div class="flex gap-2 rounded-2xl border border-custom-border bg-surface p-2">
      <button
        type="button"
        data-testid="offline-sync-tab-issues"
        class="flex-1 rounded-xl px-4 py-2.5 text-xs font-bold transition"
        :class="activeTab === 'issues' ? 'bg-primary text-surface shadow-sm' : 'text-text-secondary hover:bg-background'"
        @click="selectTab('issues')"
      >
        Antrean Review Sync
        <span
          v-if="openNeedsReview > 0"
          class="ml-1 rounded-full bg-warning/20 px-1.5 py-0.5 text-[10px]"
        >
          {{ openNeedsReview > 99 ? '99+' : openNeedsReview }}
        </span>
      </button>
      <button
        type="button"
        data-testid="offline-sync-tab-devices"
        class="flex-1 rounded-xl px-4 py-2.5 text-xs font-bold transition"
        :class="activeTab === 'devices' ? 'bg-primary text-surface shadow-sm' : 'text-text-secondary hover:bg-background'"
        @click="selectTab('devices')"
      >
        Perangkat Kasir
      </button>
    </div>

    <div
      v-if="errorMessage || validationText || detailError"
      role="alert"
      data-testid="offline-sync-error"
      class="rounded-2xl border border-error/30 bg-error/5 p-4 text-xs font-semibold text-error"
    >
      {{ detailError || errorMessage }}
      <span v-if="validationText" class="mt-1 block font-normal">{{ validationText }}</span>
    </div>

    <p
      v-if="notice"
      role="status"
      data-testid="offline-sync-notice"
      class="rounded-2xl border border-success/20 bg-success/5 p-3 text-xs font-semibold text-success"
    >
      {{ notice }}
    </p>

    <!-- ========================================== -->
    <!-- ISSUES TAB                                 -->
    <!-- ========================================== -->
    <template v-if="activeTab === 'issues'">
      <section class="flex flex-wrap items-end gap-3 rounded-2xl border border-custom-border bg-surface p-4">
        <label class="text-[11px] font-semibold text-text-secondary">
          Status
          <select
            v-model="filters.status"
            data-testid="offline-filter-status"
            aria-label="Filter status issue offline"
            class="mt-1 block rounded-xl border border-custom-border bg-surface px-3 py-1.5 text-xs"
          >
            <option value="">Semua</option>
            <option value="open">Terbuka</option>
            <option value="resolved">Selesai</option>
            <option value="ignored_info">Info Diabaikan</option>
          </select>
        </label>
        <label class="text-[11px] font-semibold text-text-secondary">
          Severity
          <select
            v-model="filters.severity"
            data-testid="offline-filter-severity"
            aria-label="Filter severity issue offline"
            class="mt-1 block rounded-xl border border-custom-border bg-surface px-3 py-1.5 text-xs"
          >
            <option value="">Semua</option>
            <option value="needs_review">Perlu Review</option>
            <option value="info">Info</option>
          </select>
        </label>
        <label class="text-[11px] font-semibold text-text-secondary">
          Tipe Issue
          <select
            v-model="filters.issue_type"
            data-testid="offline-filter-type"
            aria-label="Filter tipe issue offline"
            class="mt-1 block rounded-xl border border-custom-border bg-surface px-3 py-1.5 text-xs"
          >
            <option value="">Semua</option>
            <option v-for="[value, label] in issueTypeOptions" :key="value" :value="value">
              {{ label }}
            </option>
          </select>
        </label>
        <label class="text-[11px] font-semibold text-text-secondary">
          Dari
          <input
            v-model="filters.date_from"
            type="date"
            aria-label="Filter tanggal awal offline"
            class="mt-1 block rounded-xl border border-custom-border bg-surface px-3 py-1.5 text-xs"
          />
        </label>
        <label class="text-[11px] font-semibold text-text-secondary">
          Sampai
          <input
            v-model="filters.date_to"
            type="date"
            aria-label="Filter tanggal akhir offline"
            class="mt-1 block rounded-xl border border-custom-border bg-surface px-3 py-1.5 text-xs"
          />
        </label>
        <button
          type="button"
          data-testid="offline-sync-apply-filter"
          class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-surface"
          @click="applyFilters"
        >
          Terapkan
        </button>
        <button
          type="button"
          class="rounded-xl border border-custom-border px-4 py-2 text-xs font-semibold text-text-secondary"
          @click="resetFilters"
        >
          Reset
        </button>
      </section>

      <p v-if="isLoading" class="py-6 text-center text-xs text-text-secondary">
        Memuat antrean review offline...
      </p>

      <section v-else class="overflow-x-auto rounded-2xl border border-custom-border bg-surface">
        <table class="w-full min-w-[1080px] text-left text-xs">
          <thead class="border-b border-custom-border bg-background/60 text-[9px] uppercase text-text-secondary">
            <tr>
              <th class="px-4 py-2.5">Waktu</th>
              <th class="px-4 py-2.5">Order / Ref Offline</th>
              <th class="px-4 py-2.5">Order Resmi</th>
              <th class="px-4 py-2.5">Perangkat</th>
              <th class="px-4 py-2.5">Severity</th>
              <th class="px-4 py-2.5">Tipe</th>
              <th class="px-4 py-2.5">Status</th>
              <th class="px-4 py-2.5 text-right">Aksi</th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="issues.length === 0">
              <td colspan="8" class="px-4 py-8 text-center text-text-secondary">
                Tidak ada issue offline untuk filter ini.
              </td>
            </tr>
            <tr
              v-for="issue in issues"
              :key="issue.id"
              :data-testid="`offline-issue-row-${issue.id}`"
              class="border-t border-custom-border/50"
            >
              <td class="px-4 py-2.5 whitespace-nowrap">{{ formatOfflineDateTime(issue.created_at) }}</td>
              <td class="px-4 py-2.5">
                <p class="font-mono font-bold">{{ issue.order?.offline_ref_number ?? '—' }}</p>
                <p class="text-[10px] text-text-secondary">
                  {{ issue.order?.order_number ?? `Order #${issue.order_id}` }}
                </p>
              </td>
              <td class="px-4 py-2.5">
                <p v-if="issue.order" class="font-mono">{{ issue.order.order_number }}</p>
                <p v-if="issue.order" class="text-[10px] text-text-secondary">
                  {{ formatOfflineRupiah(issue.order.grand_total) }} · {{ issue.order.inventory_deduction_status }}
                </p>
              </td>
              <td class="px-4 py-2.5">
                {{ issue.device ? `${issue.device.device_code} · ${issue.device.label}` : '—' }}
              </td>
              <td class="px-4 py-2.5">
                <span class="rounded-full px-2 py-0.5 text-[10px] font-bold" :class="ISSUE_SEVERITY_CLASSES[issue.severity]">
                  {{ ISSUE_SEVERITY_LABELS[issue.severity] }}
                </span>
              </td>
              <td class="px-4 py-2.5">{{ ISSUE_TYPE_LABELS[issue.issue_type] }}</td>
              <td class="px-4 py-2.5">
                <span class="rounded-full px-2 py-0.5 text-[10px] font-bold" :class="ISSUE_STATUS_CLASSES[issue.status]">
                  {{ ISSUE_STATUS_LABELS[issue.status] }}
                </span>
              </td>
              <td class="px-4 py-2.5 text-right">
                <button
                  type="button"
                  :data-testid="`offline-issue-detail-${issue.id}`"
                  class="rounded-lg border border-custom-border px-2.5 py-1.5 text-[10px] font-semibold"
                  @click="openDetail(issue)"
                >
                  Detail
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </section>

      <div v-if="meta.last_page > 1" class="flex items-center justify-end gap-2 text-xs">
        <button
          type="button"
          class="rounded-lg border border-custom-border px-3 py-1.5 disabled:opacity-40"
          :disabled="meta.current_page <= 1"
          @click="goPage(meta.current_page - 1)"
        >
          Sebelumnya
        </button>
        <span>{{ meta.current_page }} / {{ meta.last_page }}</span>
        <button
          type="button"
          class="rounded-lg border border-custom-border px-3 py-1.5 disabled:opacity-40"
          :disabled="meta.current_page >= meta.last_page"
          @click="goPage(meta.current_page + 1)"
        >
          Berikutnya
        </button>
      </div>
    </template>

    <!-- ========================================== -->
    <!-- DEVICES TAB                                -->
    <!-- ========================================== -->
    <template v-else>
      <p v-if="isLoading" class="py-6 text-center text-xs text-text-secondary">
        Memuat perangkat kasir...
      </p>

      <section v-else class="overflow-x-auto rounded-2xl border border-custom-border bg-surface">
        <table class="w-full min-w-[900px] text-left text-xs">
          <thead class="border-b border-custom-border bg-background/60 text-[9px] uppercase text-text-secondary">
            <tr>
              <th class="px-4 py-2.5">Kode Perangkat</th>
              <th class="px-4 py-2.5">Label</th>
              <th class="px-4 py-2.5">Status</th>
              <th class="px-4 py-2.5">Versi Katalog</th>
              <th class="px-4 py-2.5">Terakhir Terlihat</th>
              <th class="px-4 py-2.5">Terakhir Sync</th>
              <th class="px-4 py-2.5 text-right">Aksi</th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="devices.length === 0">
              <td colspan="7" class="px-4 py-8 text-center text-text-secondary">
                Belum ada perangkat kasir terdaftar di outlet ini.
              </td>
            </tr>
            <tr
              v-for="device in devices"
              :key="device.id"
              :data-testid="`offline-device-row-${device.id}`"
              class="border-t border-custom-border/50"
            >
              <td class="px-4 py-2.5 font-mono font-bold">{{ device.device_code }}</td>
              <td class="px-4 py-2.5">{{ device.label }}</td>
              <td class="px-4 py-2.5">
                <span
                  class="rounded-full px-2 py-0.5 text-[10px] font-bold"
                  :class="device.is_active ? 'bg-success/10 text-success' : 'bg-error/10 text-error'"
                >
                  {{ device.is_active ? 'Aktif' : 'Nonaktif' }}
                </span>
              </td>
              <td class="px-4 py-2.5 font-mono text-[10px]">
                {{ device.last_catalog_version ? device.last_catalog_version.slice(0, 12) : '—' }}
              </td>
              <td class="px-4 py-2.5">{{ formatOfflineDateTime(device.last_seen_at) }}</td>
              <td class="px-4 py-2.5">{{ formatOfflineDateTime(device.last_synced_at) }}</td>
              <td class="px-4 py-2.5 text-right">
                <button
                  v-if="device.is_active"
                  type="button"
                  :data-testid="`offline-device-deactivate-${device.id}`"
                  class="rounded-lg border border-error/30 bg-error/5 px-2.5 py-1.5 text-[10px] font-semibold text-error disabled:opacity-40"
                  :disabled="isSaving"
                  @click="deactivateDevice(device.id)"
                >
                  Nonaktifkan Perangkat
                </button>
                <span v-else class="text-[10px] text-text-secondary">—</span>
              </td>
            </tr>
          </tbody>
        </table>
      </section>
    </template>

    <!-- ========================================== -->
    <!-- DETAIL MODAL                               -->
    <!-- ========================================== -->
    <Teleport to="body">
      <div
        v-if="selectedIssue"
        data-testid="offline-issue-detail-modal"
        class="fixed inset-0 z-[120] flex items-center justify-center bg-black/40 p-4 backdrop-blur-sm"
        @click.self="closeDetail"
      >
      <div
        role="dialog"
        aria-modal="true"
        aria-labelledby="offline-issue-detail-title"
        class="max-h-[90vh] w-full max-w-3xl space-y-4 overflow-y-auto rounded-3xl bg-surface p-6 shadow-2xl"
      >
        <header class="flex items-start justify-between gap-3">
          <div>
            <h2 id="offline-issue-detail-title" class="text-lg font-bold">
              {{ ISSUE_TYPE_LABELS[selectedIssue.issue_type] }}
            </h2>
            <p class="mt-1 text-xs text-text-secondary">
              {{ selectedIssue.order?.offline_ref_number ?? '—' }} ·
              {{ ISSUE_SEVERITY_LABELS[selectedIssue.severity] }} ·
              {{ ISSUE_STATUS_LABELS[selectedIssue.status] }}
            </p>
          </div>
          <button
            type="button"
            data-testid="offline-issue-detail-close"
            class="rounded-xl border border-custom-border px-3 py-1.5 text-xs font-semibold"
            @click="closeDetail"
          >
            Tutup
          </button>
        </header>

        <section class="grid gap-3 text-xs md:grid-cols-2">
          <div class="rounded-2xl border border-custom-border p-4">
            <p class="text-[10px] font-bold uppercase text-text-secondary">Order Terkait</p>
            <p class="mt-1 font-mono font-bold">
              {{ selectedIssue.order?.order_number ?? `Order #${selectedIssue.order_id}` }}
            </p>
            <p class="text-text-secondary">
              Ref offline: {{ selectedIssue.order?.offline_ref_number ?? '—' }}
            </p>
            <p class="text-text-secondary">
              Total: {{ formatOfflineRupiah(selectedIssue.order?.grand_total) }}
            </p>
            <p class="text-text-secondary">
              Pemotongan stok:
              <strong>{{ selectedIssue.order?.inventory_deduction_status ?? '—' }}</strong>
              · Review: <strong>{{ selectedIssue.order?.sync_review_status ?? '—' }}</strong>
            </p>
            <router-link
              :to="orderLink"
              data-testid="offline-issue-order-link"
              class="mt-2 inline-block font-semibold text-primary hover:underline"
            >
              Lihat order terkait
            </router-link>
          </div>
          <div class="rounded-2xl border border-custom-border p-4">
            <p class="text-[10px] font-bold uppercase text-text-secondary">Perangkat & Audit</p>
            <p class="mt-1">
              {{ selectedIssue.device ? `${selectedIssue.device.device_code} · ${selectedIssue.device.label}` : '—' }}
            </p>
            <p class="text-text-secondary">Dibuat: {{ formatOfflineDateTime(selectedIssue.created_at) }}</p>
            <p v-if="selectedIssue.resolved_at" class="text-text-secondary">
              Diselesaikan: {{ formatOfflineDateTime(selectedIssue.resolved_at) }}
            </p>
            <p v-if="selectedIssue.resolution_note" class="mt-1 text-text-secondary">
              Catatan: {{ selectedIssue.resolution_note }}
            </p>
          </div>
        </section>

        <section class="space-y-2 rounded-2xl border border-custom-border p-4 text-xs">
          <h3 class="text-sm font-bold">Perbandingan Snapshot Offline vs Katalog Aktif</h3>
          <div v-if="detailItems.length > 0" class="overflow-x-auto">
            <table class="w-full min-w-[520px] text-left text-[11px]">
              <thead class="border-b border-custom-border text-[9px] uppercase text-text-secondary">
                <tr>
                  <th class="py-1.5 pr-3">Variant</th>
                  <th class="py-1.5 pr-3">Modifier</th>
                  <th class="py-1.5 pr-3">Field / Alasan</th>
                  <th class="py-1.5 pr-3">Snapshot Offline</th>
                  <th class="py-1.5">Katalog Aktif</th>
                </tr>
              </thead>
              <tbody>
                <tr
                  v-for="(item, index) in detailItems"
                  :key="index"
                  class="border-t border-custom-border/50"
                  data-testid="offline-issue-compare-row"
                >
                  <td class="py-1.5 pr-3 font-mono">{{ item.variant_id ?? '—' }}</td>
                  <td class="py-1.5 pr-3 font-mono">{{ item.modifier_option_id ?? '—' }}</td>
                  <td class="py-1.5 pr-3">{{ item.field ?? item.reason ?? '—' }}</td>
                  <td class="py-1.5 pr-3 font-mono" data-testid="offline-issue-compare-snapshot">
                    {{ item.snapshot ?? '—' }}
                  </td>
                  <td class="py-1.5 font-mono" data-testid="offline-issue-compare-active">
                    {{ item.active ?? '—' }}
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
          <div v-if="detailRawMaterials.length > 0" class="text-[11px] text-text-secondary">
            Raw material terkait: <span class="font-mono">{{ detailRawMaterials.join(', ') }}</span>
          </div>
          <pre class="max-h-48 overflow-auto rounded-xl bg-background p-3 text-[10px] text-text-secondary">{{ prettyDetails }}</pre>
        </section>

        <p
          class="rounded-2xl border border-warning/30 bg-warning/10 p-3 text-[11px] font-semibold text-warning"
        >
          Order dengan pemotongan stok tertunda sementara dapat memicu selisih pada Laporan
          Variansi BOM hingga diselesaikan.
        </p>

        <p
          v-if="detailError"
          role="alert"
          class="rounded-2xl border border-error/30 bg-error/5 p-3 text-xs font-semibold text-error"
        >
          {{ detailError }}
        </p>

        <section class="flex flex-wrap items-center gap-2">
          <button
            v-if="selectedIssue.is_retryable"
            type="button"
            data-testid="offline-issue-retry"
            class="rounded-xl bg-primary px-4 py-2.5 text-xs font-bold text-surface disabled:opacity-50"
            :disabled="isSaving"
            @click="retryStockDeduction"
          >
            {{ isSaving ? 'Memproses...' : 'Coba Potong Stok Ulang' }}
          </button>
          <span v-if="selectedIssue.status === 'resolved'" class="text-xs font-semibold text-success">
            Issue sudah selesai.
          </span>
        </section>

        <section v-if="selectedIssue.status !== 'resolved'" class="space-y-2">
          <label class="block text-[11px] font-semibold text-text-secondary">
            Catatan penyelesaian (wajib)
            <textarea
              v-model="resolutionNote"
              data-testid="offline-issue-resolution-note"
              rows="2"
              maxlength="1000"
              aria-label="Catatan penyelesaian issue offline"
              class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm font-normal"
              placeholder="Jelaskan tindak lanjut yang sudah dilakukan..."
            />
          </label>
          <button
            type="button"
            data-testid="offline-issue-resolve"
            class="rounded-xl border border-success/40 bg-success/10 px-4 py-2.5 text-xs font-bold text-success disabled:opacity-50"
            :disabled="isSaving || resolutionNote.trim() === ''"
            @click="resolveIssue"
          >
            Tandai Selesai
          </button>
        </section>
      </div>
      </div>
    </Teleport>
  </div>
</template>
