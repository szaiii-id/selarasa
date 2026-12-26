<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { storeToRefs } from 'pinia';
import { useAuthStore } from '@/shared/stores/authStore';
import { useActiveOutletStore } from '@/shared/stores/activeOutletStore';
import MaterialCombobox from '@/features/catalog/modifiers/components/MaterialCombobox.vue';
import { useStockTransferStore } from '@/features/inventory/transfers/stores/stockTransferStore';
import {
  TRANSFER_STATUS_CLASSES,
  TRANSFER_STATUS_LABELS,
  ageBadgeLabel,
} from '@/features/inventory/transfers/utils/transferDisplay';
import type {
  StockTransfer,
  TransferDirection,
} from '@/features/inventory/transfers/types/transfer';

interface DraftItemRow {
  key: number;
  raw_material_id: number | '';
  sent_qty: string | number;
}

const router = useRouter();
const authStore = useAuthStore();
const outletStore = useActiveOutletStore();
const store = useStockTransferStore();
const { transfers, meta, isLoading, isSaving, errorMessage, validationErrors } =
  storeToRefs(store);
const { activeOutletId, activeOutlet } = storeToRefs(outletStore);

const direction = ref<TransferDirection>('all');
const statusFilter = ref('');
const search = ref('');
const page = ref(1);

const showCreate = ref(false);
const destinationOutletId = ref<number | ''>('');
const notes = ref('');
let rowKey = 1;
const draftRows = ref<DraftItemRow[]>([{ key: rowKey, raw_material_id: '', sent_qty: '' }]);
const localError = ref<string | null>(null);

const role = computed(() => authStore.user?.role ?? null);
const activeOutlets = computed(() =>
  outletStore.outlets.filter((outlet) => outlet.is_active),
);
const destinationOptions = computed(() =>
  activeOutlets.value.filter((outlet) => outlet.id !== activeOutletId.value),
);
const isActiveOutletInactive = computed(
  () => activeOutlet.value !== null && !activeOutlet.value.is_active,
);
const excludedMaterialIds = computed(() =>
  draftRows.value
    .map((row) => row.raw_material_id)
    .filter((id): id is number => typeof id === 'number'),
);
const validationText = computed(() =>
  Object.values(validationErrors.value).flat().join(' '),
);

const load = async (): Promise<void> => {
  await store.fetchList({
    page: page.value,
    per_page: 15,
    direction: direction.value,
    ...(statusFilter.value ? { status: statusFilter.value as never } : {}),
    ...(search.value.trim() ? { search: search.value.trim() } : {}),
  });
};

const selectDirection = (next: TransferDirection): void => {
  direction.value = next;
  page.value = 1;
  void load();
};

const applyFilters = (): void => {
  page.value = 1;
  void load();
};

const goPage = (next: number): void => {
  if (next < 1 || next > meta.value.last_page) return;
  page.value = next;
  void load();
};

const openCreate = (): void => {
  store.clearErrors();
  localError.value = null;
  showCreate.value = !showCreate.value;

  if (showCreate.value && destinationOutletId.value === '') {
    destinationOutletId.value = destinationOptions.value[0]?.id ?? '';
  }
};

const addRow = (): void => {
  rowKey += 1;
  draftRows.value.push({ key: rowKey, raw_material_id: '', sent_qty: '' });
};

const removeRow = (key: number): void => {
  if (draftRows.value.length <= 1) return;
  draftRows.value = draftRows.value.filter((row) => row.key !== key);
};

const submitCreate = async (): Promise<void> => {
  localError.value = null;

  if (destinationOutletId.value === '') {
    localError.value = 'Pilih outlet tujuan terlebih dahulu.';
    return;
  }

  if (destinationOutletId.value === activeOutletId.value) {
    localError.value = 'Outlet tujuan harus berbeda dari outlet sumber aktif.';
    return;
  }

  const items = [];
  for (const row of draftRows.value) {
    if (row.raw_material_id === '') {
      localError.value = 'Pilih bahan untuk setiap baris transfer.';
      return;
    }
    const sentQty = String(row.sent_qty).trim();
    if (sentQty === '' || Number(sentQty) <= 0) {
      localError.value = 'Jumlah kirim harus lebih dari 0.';
      return;
    }
    items.push({
      raw_material_id: row.raw_material_id,
      sent_qty: sentQty,
    });
  }

  const created = await store.create({
    destination_outlet_id: destinationOutletId.value,
    notes: notes.value.trim() || null,
    items,
  });

  if (created) {
    showCreate.value = false;
    await router.push({ name: 'InventoryTransferDetail', params: { id: created.id } });
  }
};

const openDetail = (transfer: StockTransfer): void => {
  void router.push({ name: 'InventoryTransferDetail', params: { id: transfer.id } });
};

const formatDate = (value: string | null): string => {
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

onMounted(() => {
  void load();
});
</script>

<template>
  <div class="flex flex-col gap-5 pb-12">
    <header class="flex flex-wrap items-start justify-between gap-4 rounded-3xl border border-custom-border bg-surface p-6 shadow-sm">
      <div>
        <h1 class="text-2xl font-bold text-text-primary">Transfer Stok</h1>
        <p class="mt-1 text-sm text-text-secondary">
          Kirim bahan antar outlet dengan status in-transit, penerimaan, dan selisih pengiriman.
        </p>
        <p class="mt-1 text-xs text-text-secondary">
          Sumber aktif: {{ activeOutlet ? `${activeOutlet.code} — ${activeOutlet.name}` : 'Belum ada outlet' }}
          <span v-if="role === 'inventory'" class="ml-1 rounded bg-primary/10 px-1.5 py-0.5 font-semibold text-primary">
            Qty-only (tanpa nilai Rp)
          </span>
        </p>
      </div>
      <button
        type="button"
        data-testid="open-transfer-create"
        class="rounded-xl bg-primary px-4 py-2.5 text-sm font-bold text-surface"
        :disabled="isActiveOutletInactive"
        @click="openCreate"
      >
        + Transfer
      </button>
    </header>

    <p
      v-if="isActiveOutletInactive"
      role="status"
      class="rounded-2xl border border-warning/30 bg-warning/10 p-3 text-xs font-semibold text-warning"
    >
      Outlet aktif sedang nonaktif. Transfer tidak dapat dibuat atau diproses.
    </p>

    <div
      v-if="errorMessage || localError || validationText"
      role="alert"
      class="rounded-2xl border border-error/30 bg-error/5 p-4 text-xs font-semibold text-error"
    >
      {{ localError || errorMessage }}
      <span v-if="validationText" class="mt-1 block font-normal">{{ validationText }}</span>
    </div>

    <section
      v-if="showCreate"
      data-testid="transfer-create-panel"
      aria-label="Buat transfer stok"
      class="space-y-4 rounded-2xl border border-custom-border bg-surface p-5"
    >
      <div class="flex items-center justify-between">
        <h2 class="text-sm font-bold">Draft Transfer Baru</h2>
        <button type="button" class="text-xs text-text-secondary" @click="showCreate = false">Tutup</button>
      </div>

      <div class="grid gap-3 md:grid-cols-2">
        <label class="text-xs font-semibold text-text-secondary">
          Outlet tujuan
          <select
            v-model="destinationOutletId"
            aria-label="Outlet tujuan"
            class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2"
          >
            <option value="">Pilih outlet tujuan</option>
            <option v-for="outlet in destinationOptions" :key="outlet.id" :value="outlet.id">
              {{ outlet.code }} — {{ outlet.name }} ({{ outlet.timezone }})
            </option>
          </select>
          <span v-if="destinationOptions.length === 0" class="mt-1 block font-normal text-warning">
            Belum ada outlet tujuan aktif lain yang dapat diakses.
          </span>
        </label>
        <label class="text-xs font-semibold text-text-secondary">
          Catatan
          <input
            v-model="notes"
            aria-label="Catatan transfer"
            class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2"
            placeholder="Opsional"
          />
        </label>
      </div>

      <div class="space-y-2">
        <div
          v-for="(row, index) in draftRows"
          :key="row.key"
          class="grid gap-2 rounded-xl border border-custom-border/70 p-3 md:grid-cols-[minmax(0,1fr)_140px_40px]"
        >
          <label class="text-[11px] font-semibold text-text-secondary">
            Bahan baris {{ index + 1 }}
            <MaterialCombobox
              v-model="row.raw_material_id"
              :combo-label="`Pilih bahan baris ${index + 1}`"
              :excluded-ids="excludedMaterialIds.filter((id) => id !== row.raw_material_id)"
            />
          </label>
          <label class="text-[11px] font-semibold text-text-secondary">
            Jumlah kirim
            <input
              v-model="row.sent_qty"
              type="number"
              min="0"
              step="any"
              :aria-label="`Jumlah kirim baris ${index + 1}`"
              class="mt-1 block w-full rounded-lg border border-white/70 bg-white/70 px-3 py-2 text-sm"
              placeholder="0"
            />
          </label>
          <button
            type="button"
            class="self-end rounded-lg border border-custom-border px-2 py-2 text-xs text-text-secondary disabled:opacity-40"
            :disabled="draftRows.length <= 1"
            :aria-label="`Hapus baris ${index + 1}`"
            @click="removeRow(row.key)"
          >
            ✕
          </button>
        </div>
        <button
          type="button"
          class="rounded-xl border border-dashed border-custom-border px-3 py-1.5 text-xs font-semibold text-text-secondary hover:bg-white/50"
          @click="addRow"
        >
          + Tambah Bahan
        </button>
      </div>

      <button
        type="button"
        class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-surface disabled:opacity-50"
        :disabled="isSaving"
        @click="submitCreate"
      >
        {{ isSaving ? 'Menyimpan...' : 'Simpan Draft Transfer' }}
      </button>
    </section>

    <section class="flex flex-wrap items-end gap-3 rounded-2xl border border-white/60 bg-white/40 p-4">
      <div class="flex rounded-xl border border-custom-border bg-surface p-1" role="tablist" aria-label="Arah transfer">
        <button
          v-for="item in [
            { value: 'all', label: 'Semua' },
            { value: 'outgoing', label: 'Keluar' },
            { value: 'incoming', label: 'Masuk' },
          ]"
          :key="item.value"
          type="button"
          role="tab"
          :aria-selected="direction === item.value"
          class="rounded-lg px-3 py-1.5 text-[11px] font-semibold"
          :class="direction === item.value ? 'bg-primary text-surface' : 'text-text-secondary'"
          @click="selectDirection(item.value as TransferDirection)"
        >
          {{ item.label }}
        </button>
      </div>

      <label class="text-[11px]">
        <span class="font-semibold text-text-secondary">Status</span>
        <select
          v-model="statusFilter"
          aria-label="Filter status transfer"
          class="mt-1 block rounded-xl border border-custom-border bg-surface px-3 py-1.5"
        >
          <option value="">Semua status</option>
          <option value="draft">draft</option>
          <option value="in_transit">in_transit</option>
          <option value="received">received</option>
          <option value="cancelled">cancelled</option>
        </select>
      </label>

      <label class="min-w-48 flex-1 text-[11px]">
        <span class="font-semibold text-text-secondary">Cari nomor transfer</span>
        <input
          v-model="search"
          aria-label="Cari nomor transfer"
          class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-1.5"
          placeholder="TRF-..."
          @keyup.enter="applyFilters"
        />
      </label>
      <button
        type="button"
        class="rounded-xl bg-primary px-4 py-2 text-[11px] font-bold text-surface"
        @click="applyFilters"
      >
        Terapkan
      </button>
    </section>

    <p v-if="isLoading" class="py-6 text-center text-xs text-text-secondary">Memuat transfer stok...</p>

    <section v-else class="overflow-x-auto rounded-2xl border border-white/60 bg-white/40">
      <table class="w-full min-w-[860px] text-left text-xs">
        <thead class="border-b border-custom-border bg-background/60 text-[9px] uppercase text-text-secondary">
          <tr>
            <th class="px-4 py-2">Nomor</th>
            <th class="px-4 py-2">Rute</th>
            <th class="px-4 py-2">Status</th>
            <th class="px-4 py-2">Dibuat</th>
            <th class="px-4 py-2 text-right">Item</th>
          </tr>
        </thead>
        <tbody>
          <tr v-if="transfers.length === 0">
            <td colspan="5" class="px-4 py-8 text-center text-text-secondary">Belum ada transfer stok.</td>
          </tr>
          <tr
            v-for="transfer in transfers"
            :key="transfer.id"
            class="cursor-pointer border-t border-custom-border/50 hover:bg-white/40"
            @click="openDetail(transfer)"
          >
            <td class="px-4 py-2.5 font-bold">{{ transfer.transfer_number }}</td>
            <td class="px-4 py-2.5">
              {{ transfer.source_outlet?.code ?? transfer.source_outlet_id }}
              →
              {{ transfer.destination_outlet?.code ?? transfer.destination_outlet_id }}
            </td>
            <td class="px-4 py-2.5">
              <span
                class="rounded-full px-2 py-0.5 text-[10px] font-bold"
                :class="TRANSFER_STATUS_CLASSES[transfer.status]"
              >
                {{ TRANSFER_STATUS_LABELS[transfer.status] }}
              </span>
              <span
                v-if="transfer.status === 'in_transit' && ageBadgeLabel(transfer.is_critical_48h, transfer.is_overdue_24h)"
                class="ml-1 rounded-full px-2 py-0.5 text-[10px] font-bold"
                :class="transfer.is_critical_48h ? 'bg-error/10 text-error' : 'bg-warning/15 text-warning'"
                :data-testid="transfer.is_critical_48h ? 'transfer-age-critical' : 'transfer-age-overdue'"
              >
                {{ ageBadgeLabel(transfer.is_critical_48h, transfer.is_overdue_24h) }}
              </span>
            </td>
            <td class="px-4 py-2.5">{{ formatDate(transfer.created_at) }}</td>
            <td class="px-4 py-2.5 text-right tabular-nums">{{ transfer.items?.length ?? 0 }}</td>
          </tr>
        </tbody>
      </table>
    </section>

    <div v-if="meta.last_page > 1" class="flex items-center justify-end gap-2 text-xs">
      <button
        type="button"
        class="rounded-lg border border-custom-border px-3 py-1 disabled:opacity-40"
        :disabled="meta.current_page <= 1"
        @click="goPage(meta.current_page - 1)"
      >
        Sebelumnya
      </button>
      <span>{{ meta.current_page }} / {{ meta.last_page }}</span>
      <button
        type="button"
        class="rounded-lg border border-custom-border px-3 py-1 disabled:opacity-40"
        :disabled="meta.current_page >= meta.last_page"
        @click="goPage(meta.current_page + 1)"
      >
        Berikutnya
      </button>
    </div>
  </div>
</template>
