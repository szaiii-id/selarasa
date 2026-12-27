<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { storeToRefs } from 'pinia';
import { useRefundRestockStore } from '@/features/inventory/refund-restocks/stores/refundRestockStore';
import { useAuthStore } from '@/shared/stores/authStore';
import { formatApiCurrency } from '@/features/inventory/shared/utils/inventoryNumber';
import type { RefundRestockItem, RefundRestockStatus } from '@/features/inventory/refund-restocks/types/refundRestock';

const store = useRefundRestockStore();
const authStore = useAuthStore();
const { items, isLoading, isSaving, errorMessage, successMessage, meta, deferredCount } = storeToRefs(store);

const canWrite = computed(() => ['admin', 'manager'].includes(authStore.user?.role ?? ''));
const dismissTarget = ref<RefundRestockItem | null>(null);
const dismissNote = ref('');

const statusOptions: Array<{ value: RefundRestockStatus | ''; label: string }> = [
  { value: '', label: 'Semua' },
  { value: 'deferred', label: 'Deferred' },
  { value: 'pending_gateway', label: 'Pending Gateway' },
  { value: 'posted', label: 'Posted' },
  { value: 'cancelled', label: 'Cancelled' },
];

const statusLabel: Record<RefundRestockStatus, string> = {
  pending_gateway: 'Menunggu gateway',
  posted: 'Posted',
  deferred: 'Deferred',
  cancelled: 'Cancelled',
};

const statusClass: Record<RefundRestockStatus, string> = {
  pending_gateway: 'bg-info/10 text-info',
  posted: 'bg-success/10 text-success',
  deferred: 'bg-warning/15 text-warning',
  cancelled: 'bg-error/10 text-error',
};

const formatDateTime = (value: string | null): string =>
  value ? new Date(value).toLocaleString('id-ID', { dateStyle: 'medium', timeStyle: 'short' }) : '—';

const load = () => store.fetchItems();

const changeStatus = (status: RefundRestockStatus | '') => {
  void store.setStatus(status);
};

const retry = async (item: RefundRestockItem) => {
  await store.retry(item.id);
};

const openDismiss = (item: RefundRestockItem) => {
  dismissTarget.value = item;
  dismissNote.value = '';
  store.clearMessages();
};

const submitDismiss = async () => {
  if (!dismissTarget.value || dismissNote.value.trim().length < 3) return;
  const ok = await store.dismiss(dismissTarget.value.id, dismissNote.value.trim());
  if (ok) {
    dismissTarget.value = null;
    dismissNote.value = '';
  }
};

onMounted(load);
</script>

<template>
  <div class="space-y-5 pb-12" data-testid="refund-restock-page">
    <header class="flex flex-wrap items-start justify-between gap-4 rounded-3xl border border-custom-border bg-surface p-6 shadow-sm">
      <div>
        <h1 class="text-2xl font-bold">Refund Restocks</h1>
        <p class="mt-1 text-xs text-text-secondary">
          Antrean restock pasca-refund yang menunggu gateway, tertunda karena baseline WAC, sudah diposting, atau dibatalkan.
        </p>
      </div>
      <div class="flex items-center gap-2">
        <span
          v-if="deferredCount > 0"
          data-testid="refund-restock-deferred-badge"
          class="rounded-full bg-warning/15 px-3 py-1 text-[11px] font-bold text-warning"
        >
          {{ deferredCount }} deferred
        </span>
        <button type="button" class="rounded-xl border border-custom-border px-4 py-2 text-xs font-semibold hover:bg-white/60" @click="load">
          Refresh
        </button>
      </div>
    </header>

    <p v-if="errorMessage" role="alert" class="rounded-2xl border border-error/30 bg-error/5 p-3 text-xs font-semibold text-error">
      {{ errorMessage }}
    </p>
    <p v-if="successMessage" data-testid="refund-restock-success" class="rounded-2xl border border-success/20 bg-success/5 p-3 text-xs font-semibold text-success">
      {{ successMessage }}
    </p>

    <div class="flex flex-wrap gap-2">
      <button
        v-for="option in statusOptions"
        :key="option.value"
        type="button"
        :data-testid="`refund-restock-filter-${option.value || 'all'}`"
        class="rounded-full border px-3 py-1 text-[11px] font-semibold"
        :class="store.filters.status === option.value ? 'border-primary bg-primary/10 text-primary' : 'border-custom-border text-text-secondary'"
        @click="changeStatus(option.value)"
      >
        {{ option.label }}
      </button>
    </div>

    <section class="overflow-hidden rounded-3xl border border-custom-border bg-surface shadow-sm">
      <div v-if="isLoading && items.length === 0" class="p-12 text-center text-xs text-text-secondary">
        Memuat antrean refund restock...
      </div>
      <div v-else-if="items.length === 0" class="p-12 text-center text-xs text-text-secondary">
        Tidak ada antrean refund restock.
      </div>
      <div v-else class="overflow-x-auto">
        <table class="w-full text-left text-xs">
          <thead class="border-b border-custom-border text-[10px] uppercase tracking-wider text-text-secondary">
            <tr>
              <th class="px-4 py-3">Order / Item</th>
              <th class="px-4 py-3">Status</th>
              <th class="px-4 py-3 text-right">Qty Restock</th>
              <th class="px-4 py-3">Snapshot Bahan</th>
              <th class="px-4 py-3">Refund</th>
              <th class="px-4 py-3">Waktu</th>
              <th v-if="canWrite" class="px-4 py-3 text-right">Aksi</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-custom-border/50">
            <tr v-for="item in items" :key="item.id" :data-testid="`refund-restock-row-${item.id}`">
              <td class="px-4 py-3">
                <p class="font-bold">{{ item.order?.order_number ?? `Order #${item.order_id}` }}</p>
                <p class="mt-0.5 text-[10px] text-text-secondary">
                  {{ item.order_item?.product_name ?? 'Item' }}
                  <template v-if="item.order_item?.variant_name"> · {{ item.order_item.variant_name }}</template>
                </p>
              </td>
              <td class="px-4 py-3">
                <span class="rounded-full px-2 py-0.5 text-[10px] font-bold" :class="statusClass[item.status]">
                  {{ statusLabel[item.status] }}
                </span>
                <p v-if="item.deferred_reason" class="mt-1 text-[10px] text-warning">{{ item.deferred_reason }}</p>
                <p v-if="item.resolution_note" class="mt-1 text-[10px] text-text-secondary">{{ item.resolution_note }}</p>
              </td>
              <td class="px-4 py-3 text-right font-mono">{{ item.restock_qty }}</td>
              <td class="px-4 py-3">
                <ul class="space-y-0.5 text-[10px]">
                  <li v-for="snapshot in item.material_snapshots" :key="snapshot.raw_material_id" class="font-mono">
                    Bahan #{{ snapshot.raw_material_id }} · {{ snapshot.qty_base }}
                    <template v-if="snapshot.total_cost"> · {{ formatApiCurrency(snapshot.total_cost) }}</template>
                    <template v-if="snapshot.stock_movement_id"> · mv #{{ snapshot.stock_movement_id }}</template>
                  </li>
                </ul>
              </td>
              <td class="px-4 py-3">
                <p class="font-mono text-[10px]">{{ item.refund?.uuid?.slice(0, 8) ?? `#${item.refund_id}` }}</p>
                <p class="text-[10px] text-text-secondary">{{ item.refund?.status ?? '—' }}</p>
              </td>
              <td class="px-4 py-3 text-[10px] text-text-secondary">
                <p>{{ formatDateTime(item.created_at) }}</p>
                <p v-if="item.posted_at">Posted {{ formatDateTime(item.posted_at) }}</p>
              </td>
              <td v-if="canWrite" class="px-4 py-3 text-right">
                <div class="flex justify-end gap-2">
                  <button
                    v-if="item.status === 'deferred'"
                    type="button"
                    :data-testid="`refund-restock-retry-${item.id}`"
                    class="rounded-lg bg-primary px-3 py-1.5 text-[10px] font-bold text-surface disabled:opacity-40"
                    :disabled="isSaving"
                    @click="retry(item)"
                  >
                    Coba Restock Ulang
                  </button>
                  <button
                    v-if="item.status === 'deferred' || item.status === 'pending_gateway'"
                    type="button"
                    :data-testid="`refund-restock-dismiss-${item.id}`"
                    class="rounded-lg border border-error/30 px-3 py-1.5 text-[10px] font-bold text-error disabled:opacity-40"
                    :disabled="isSaving"
                    @click="openDismiss(item)"
                  >
                    Batalkan Restock
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <footer class="flex items-center justify-between border-t border-custom-border px-4 py-3 text-[11px] text-text-secondary">
        <span>Total {{ meta.total }} antrean</span>
        <span>Halaman {{ meta.current_page }} / {{ meta.last_page }}</span>
      </footer>
    </section>

    <div v-if="dismissTarget" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" @click.self="dismissTarget = null">
      <div class="w-full max-w-md space-y-4 rounded-2xl bg-surface p-6 shadow-2xl" role="dialog" aria-modal="true" data-testid="refund-restock-dismiss-modal">
        <h2 class="text-sm font-bold">Batalkan Restock</h2>
        <p class="text-xs text-text-secondary">
          Barang tidak jadi dikembalikan ke stok. Catatan wajib diisi untuk audit.
        </p>
        <textarea
          v-model="dismissNote"
          rows="3"
          maxlength="1000"
          data-testid="refund-restock-dismiss-note"
          placeholder="Catatan penyelesaian (wajib, min. 3 karakter)"
          class="w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-xs"
        ></textarea>
        <p v-if="errorMessage" class="text-[11px] text-error">{{ errorMessage }}</p>
        <div class="flex justify-end gap-2">
          <button type="button" class="rounded-xl border border-custom-border px-4 py-2 text-xs font-semibold" @click="dismissTarget = null">
            Tutup
          </button>
          <button
            type="button"
            data-testid="refund-restock-dismiss-submit"
            class="rounded-xl bg-error px-4 py-2 text-xs font-bold text-white disabled:opacity-40"
            :disabled="isSaving || dismissNote.trim().length < 3"
            @click="submitDismiss"
          >
            Batalkan Restock
          </button>
        </div>
      </div>
    </div>
  </div>
</template>
