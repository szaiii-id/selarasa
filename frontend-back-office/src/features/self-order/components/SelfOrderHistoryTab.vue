<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { useSelfOrderStore } from '../stores/selfOrderStore';
import type { SelfOrderHistoryItem, SelfOrderRequestStatus } from '../types/selfOrder';

const store = useSelfOrderStore();

const statusFilter = ref<string>('');
const tableFilter = ref<string>('');
const search = ref<string>('');
const expandedId = ref<number | null>(null);

const STATUS_LABELS: Record<SelfOrderRequestStatus, string> = {
  pending_confirmation: 'Menunggu Konfirmasi',
  confirmed: 'Dikonfirmasi',
  rejected: 'Ditolak',
  expired: 'Kedaluwarsa',
  cancelled: 'Dibatalkan',
};

const statusLabel = (status: SelfOrderRequestStatus): string => STATUS_LABELS[status] ?? status;

const statusTone = (status: SelfOrderRequestStatus): string => {
  switch (status) {
    case 'confirmed':
      return 'border-success/30 bg-success/10 text-success';
    case 'rejected':
    case 'cancelled':
      return 'border-error/30 bg-error/10 text-error';
    case 'expired':
      return 'border-warning/30 bg-warning/10 text-warning';
    default:
      return 'border-primary/30 bg-primary/10 text-primary';
  }
};

const formatMoney = (value: string): string => {
  const numeric = Number(value);
  if (!Number.isFinite(numeric)) return value;
  return new Intl.NumberFormat('id-ID', {
    style: 'currency',
    currency: 'IDR',
    maximumFractionDigits: 0,
  }).format(numeric);
};

const formatDate = (value: string | null): string => {
  if (!value) return '—';
  const parsed = new Date(value);
  return Number.isNaN(parsed.getTime()) ? value : parsed.toLocaleString('id-ID');
};

const currentFilters = (page = 1) => ({
  ...(statusFilter.value ? { status: statusFilter.value } : {}),
  ...(tableFilter.value ? { table_id: Number(tableFilter.value) } : {}),
  ...(search.value.trim() ? { search: search.value.trim() } : {}),
  page,
  per_page: 15,
});

const load = async (page = 1): Promise<void> => {
  await store.loadRequests(currentFilters(page));
};

const toggleDetails = (item: SelfOrderHistoryItem): void => {
  expandedId.value = expandedId.value === item.id ? null : item.id;
};

const goToPage = async (page: number): Promise<void> => {
  if (page < 1 || page > store.meta.last_page) return;
  await load(page);
};

onMounted(async () => {
  store.clearFeedback();
  await Promise.all([store.loadTables(), load(1)]);
});
</script>

<template>
  <section class="space-y-4" aria-labelledby="self-order-history-title" data-testid="self-order-history-tab">
    <div class="rounded-3xl border border-custom-border bg-surface p-5 shadow-sm">
      <h2 id="self-order-history-title" class="text-base font-black text-text-primary">Riwayat Request</h2>
      <p class="mt-1 text-xs text-text-secondary">
        Audit pesanan mandiri tamu: status staging, hasil konfirmasi/tolak kasir, dan item snapshot.
      </p>

      <form class="mt-4 grid gap-3 md:grid-cols-4" @submit.prevent="load(1)">
        <div>
          <label for="self-order-history-status" class="mb-1 block text-[11px] font-bold text-text-secondary">Status</label>
          <select
            id="self-order-history-status"
            v-model="statusFilter"
            data-testid="self-order-history-status"
            class="w-full rounded-xl border border-custom-border bg-background px-3 py-2 text-xs outline-none focus:border-primary"
            @change="load(1)"
          >
            <option value="">Semua status</option>
            <option value="pending_confirmation">Menunggu Konfirmasi</option>
            <option value="confirmed">Dikonfirmasi</option>
            <option value="rejected">Ditolak</option>
            <option value="expired">Kedaluwarsa</option>
            <option value="cancelled">Dibatalkan</option>
          </select>
        </div>
        <div>
          <label for="self-order-history-table" class="mb-1 block text-[11px] font-bold text-text-secondary">Meja</label>
          <select
            id="self-order-history-table"
            v-model="tableFilter"
            data-testid="self-order-history-table"
            class="w-full rounded-xl border border-custom-border bg-background px-3 py-2 text-xs outline-none focus:border-primary"
            @change="load(1)"
          >
            <option value="">Semua meja</option>
            <option v-for="table in store.tables" :key="table.table_id" :value="String(table.table_id)">
              {{ table.code }} — {{ table.name }}
            </option>
          </select>
        </div>
        <div>
          <label for="self-order-history-search" class="mb-1 block text-[11px] font-bold text-text-secondary">Cari</label>
          <input
            id="self-order-history-search"
            v-model="search"
            type="search"
            placeholder="Kode request / nama tamu"
            data-testid="self-order-history-search"
            class="w-full rounded-xl border border-custom-border bg-background px-3 py-2 text-xs outline-none focus:border-primary"
          />
        </div>
        <div class="flex items-end">
          <button
            type="submit"
            class="w-full rounded-xl bg-primary px-4 py-2 text-xs font-bold text-surface disabled:opacity-50"
            :disabled="store.loadingRequests"
            data-testid="self-order-history-apply"
          >
            Terapkan Filter
          </button>
        </div>
      </form>
    </div>

    <p
      v-if="store.errorMessage"
      role="alert"
      class="rounded-2xl border border-error/30 bg-error/5 p-3 text-xs font-semibold text-error"
      data-testid="self-order-history-error"
    >
      {{ store.errorMessage }}
    </p>

    <div
      v-if="store.loadingRequests && store.requests.length === 0"
      class="rounded-3xl border border-custom-border bg-surface p-8 text-center text-sm text-text-secondary"
    >
      Memuat riwayat request...
    </div>

    <div
      v-else-if="store.requests.length === 0"
      class="rounded-3xl border border-dashed border-custom-border bg-surface p-8 text-center text-sm text-text-secondary"
      data-testid="self-order-history-empty"
    >
      Belum ada request Self Order untuk filter ini.
    </div>

    <div v-else class="space-y-3">
      <article
        v-for="item in store.requests"
        :key="item.id"
        class="rounded-3xl border border-custom-border bg-surface p-4 shadow-sm"
        :data-testid="`self-order-history-item-${item.id}`"
      >
        <div class="flex flex-wrap items-start justify-between gap-3">
          <div class="min-w-0">
            <div class="flex flex-wrap items-center gap-2">
              <p class="text-sm font-black text-text-primary">{{ item.request_code }}</p>
              <span
                class="rounded-full border px-2.5 py-0.5 text-[10px] font-bold uppercase"
                :class="statusTone(item.status)"
              >
                {{ statusLabel(item.status) }}
              </span>
            </div>
            <p class="mt-1 text-xs font-semibold text-text-secondary">
              {{ item.table_label ?? `Meja #${item.table_id}` }}
              <span v-if="item.guest_name"> · {{ item.guest_name }}</span>
              · {{ formatDate(item.created_at) }}
            </p>
            <p v-if="item.reviewed_by" class="mt-0.5 text-[11px] text-text-secondary">
              Ditinjau: {{ item.reviewed_by }} · {{ formatDate(item.reviewed_at) }}
            </p>
            <p v-if="item.reject_reason" class="mt-1 text-[11px] font-semibold text-error">
              Alasan tolak: {{ item.reject_reason }}
            </p>
            <p v-if="item.order_note" class="mt-1 text-[11px] italic text-text-secondary">
              Catatan: {{ item.order_note }}
            </p>
          </div>
          <div class="text-right">
            <p class="text-sm font-black tabular-nums text-primary">{{ formatMoney(item.estimated_total) }}</p>
            <p class="text-[10px] text-text-secondary">{{ item.items.length }} baris item</p>
            <button
              type="button"
              class="mt-2 rounded-xl border border-custom-border px-3 py-1.5 text-[11px] font-bold text-text-secondary hover:bg-background"
              :data-testid="`self-order-history-toggle-${item.id}`"
              @click="toggleDetails(item)"
            >
              {{ expandedId === item.id ? 'Sembunyikan Detail' : 'Lihat Detail' }}
            </button>
          </div>
        </div>

        <div v-if="expandedId === item.id" class="mt-3 space-y-2 rounded-2xl bg-background p-3">
          <div
            v-for="(line, index) in item.items"
            :key="`${item.id}-${index}`"
            class="flex items-start justify-between gap-3 rounded-xl bg-surface p-2.5 text-xs"
          >
            <div class="min-w-0">
              <p class="font-bold text-text-primary">{{ line.qty }}× {{ line.name }}</p>
              <p class="text-[11px] text-text-secondary">{{ line.variant_name }}</p>
              <p v-if="line.modifiers.length > 0" class="text-[11px] text-text-secondary">
                {{ line.modifiers.map((modifier) => modifier.name).join(', ') }}
              </p>
              <p v-if="line.item_note" class="text-[11px] italic text-text-secondary">
                Catatan: {{ line.item_note }}
              </p>
            </div>
            <span class="shrink-0 font-bold tabular-nums">{{ formatMoney(line.line_total) }}</span>
          </div>
          <div class="flex flex-wrap items-center gap-3 border-t border-custom-border pt-2 text-[11px] text-text-secondary">
            <span>Subtotal: {{ formatMoney(item.subtotal) }}</span>
            <span>Service: {{ formatMoney(item.service_charge_amount) }}</span>
            <span>Pajak: {{ formatMoney(item.tax_amount) }}</span>
            <span v-if="item.open_bill_id !== null">
              Open Bill #{{ item.open_bill_id }} · Ronde {{ item.open_bill_round_no ?? '—' }}
            </span>
          </div>
        </div>
      </article>

      <div class="flex items-center justify-between gap-3 rounded-2xl border border-custom-border bg-surface px-4 py-3 text-xs text-text-secondary">
        <span>
          Halaman {{ store.meta.current_page }} / {{ store.meta.last_page }} · {{ store.meta.total }} request
        </span>
        <div class="flex items-center gap-2">
          <button
            type="button"
            class="rounded-xl border border-custom-border px-3 py-1.5 font-bold disabled:opacity-40"
            :disabled="store.loadingRequests || store.meta.current_page <= 1"
            @click="goToPage(store.meta.current_page - 1)"
          >
            Sebelumnya
          </button>
          <button
            type="button"
            class="rounded-xl border border-custom-border px-3 py-1.5 font-bold disabled:opacity-40"
            :disabled="store.loadingRequests || store.meta.current_page >= store.meta.last_page"
            @click="goToPage(store.meta.current_page + 1)"
          >
            Berikutnya
          </button>
        </div>
      </div>
    </div>
  </section>
</template>
