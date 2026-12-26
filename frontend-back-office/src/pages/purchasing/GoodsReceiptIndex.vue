<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { storeToRefs } from 'pinia';
import { useAuthStore } from '@/shared/stores/authStore';
import { useActiveOutletStore } from '@/shared/stores/activeOutletStore';
import { useGoodsReceiptStore } from '@/features/purchasing/stores/goodsReceiptStore';
import {
  GR_STATUS_CLASSES,
  GR_STATUS_LABELS,
  REJECT_REASON_OPTIONS,
  formatDateID,
  todayLocalDate,
} from '@/features/purchasing/utils/purchasingDisplay';
import type {
  GoodsReceiptItemPayload,
  GoodsReceiptPayload,
  GoodsReceiptStatus,
  PurchaseOrder,
} from '@/features/purchasing/types/purchasing';

interface ReceiveRow {
  purchase_order_item_id: number;
  name: string;
  sku: string;
  unit: string;
  ordered: string;
  remaining: string;
  received_input_qty: string;
  rejected_input_qty: string;
  reject_reason: string;
  reject_notes: string;
}

const router = useRouter();
const authStore = useAuthStore();
const outletStore = useActiveOutletStore();
const store = useGoodsReceiptStore();
const { receipts, receivablePos, meta, isLoading, isSaving, errorMessage, validationErrors } =
  storeToRefs(store);
const { activeOutlet } = storeToRefs(outletStore);

const role = computed(() => authStore.user?.role ?? null);
const isInventory = computed(() => role.value === 'inventory');
const canViewCosts = computed(() => role.value === 'admin' || role.value === 'manager');
const validationText = computed(() => Object.values(validationErrors.value).flat().join(' '));
const errorText = computed(() => errorMessage.value || validationText.value);

const statusFilter = ref('');
const search = ref('');
const page = ref(1);
const notice = ref<string | null>(null);
const statusOptions: GoodsReceiptStatus[] = ['draft', 'posted', 'cancelled'];
const localError = ref<string | null>(null);

const showCreate = ref(false);
const selectedPoId = ref<number | ''>('');
const receivedDate = ref(todayLocalDate());
const deliveryNote = ref('');
const notes = ref('');
const receiveRows = ref<ReceiveRow[]>([]);

const selectedPo = computed<PurchaseOrder | null>(() =>
  selectedPoId.value === '' ? null : receivablePos.value.find((po) => po.id === selectedPoId.value) ?? null,
);

const load = async (): Promise<void> => {
  await store.fetchList({
    page: page.value,
    per_page: 15,
    ...(statusFilter.value ? { status: statusFilter.value } : {}),
    ...(search.value.trim() ? { search: search.value.trim() } : {}),
  });
};

const openCreate = async (): Promise<void> => {
  store.clearErrors();
  localError.value = null;
  notice.value = null;
  showCreate.value = true;
  if (receivablePos.value.length === 0) {
    await store.fetchReceivablePos();
  }
  if (selectedPoId.value === '') {
    selectedPoId.value = receivablePos.value[0]?.id ?? '';
  }
  receivedDate.value = todayLocalDate();
  deliveryNote.value = '';
  notes.value = '';
};

const buildRows = (po: PurchaseOrder | null): ReceiveRow[] => {
  if (!po?.items) return [];
  return po.items.map((item) => ({
    purchase_order_item_id: item.id,
    name: item.raw_material?.name ?? `Bahan #${item.raw_material_id}`,
    sku: item.raw_material?.sku ?? '—',
    unit: item.purchase_unit?.code ?? item.base_unit?.code ?? item.raw_material?.base_unit?.code ?? '',
    ordered: item.ordered_input_qty,
    remaining: item.remaining_input_qty,
    received_input_qty: item.remaining_input_qty,
    rejected_input_qty: '0',
    reject_reason: '',
    reject_notes: '',
  }));
};

watch(selectedPo, (po) => {
  receiveRows.value = buildRows(po);
});

const submitCreate = async (): Promise<void> => {
  localError.value = null;
  if (selectedPoId.value === '') {
    localError.value = 'Pilih purchase order terlebih dahulu.';
    return;
  }
  const items: GoodsReceiptItemPayload[] = [];
  for (const row of receiveRows.value) {
    const received = row.received_input_qty.trim() === '' ? '0' : row.received_input_qty.trim();
    const rejected = row.rejected_input_qty.trim() === '' ? '0' : row.rejected_input_qty.trim();
    if (Number.isNaN(Number(received)) || Number.isNaN(Number(rejected))) {
      localError.value = 'Jumlah diterima dan ditolak harus berupa angka.';
      return;
    }
    if (Number(received) === 0 && Number(rejected) === 0) continue;
    if (Number(rejected) > 0 && row.reject_reason === '') {
      localError.value = 'Pilih alasan untuk jumlah yang ditolak.';
      return;
    }
    items.push({
      purchase_order_item_id: row.purchase_order_item_id,
      received_input_qty: received,
      rejected_input_qty: rejected,
      ...(Number(rejected) > 0
        ? {
            reject_reason: row.reject_reason,
            reject_notes: row.reject_notes.trim() || null,
          }
        : {}),
    });
  }
  if (items.length === 0) {
    localError.value = 'Minimal satu item harus memiliki jumlah diterima atau ditolak.';
    return;
  }
  const payload: GoodsReceiptPayload = {
    purchase_order_id: selectedPoId.value,
    received_date: receivedDate.value || todayLocalDate(),
    delivery_note_number: deliveryNote.value.trim() || null,
    notes: notes.value.trim() || null,
    items,
  };
  const created = await store.create(payload);
  if (created) {
    showCreate.value = false;
    await router.push({ name: 'PurchasingGoodsReceiptDetail', params: { id: created.id } });
  }
};

const openDetail = (id: number): void => {
  void router.push({ name: 'PurchasingGoodsReceiptDetail', params: { id } });
};

const openReceiverFromRow = (status: GoodsReceiptStatus): boolean => status === 'posted';

const goPage = (next: number): void => {
  if (next < 1 || next > meta.value.last_page) return;
  page.value = next;
  void load();
};

onMounted(() => {
  void load();
  void store.fetchReceivablePos();
});
</script>

<template>
  <div class="flex flex-col gap-5 pb-12">
    <header class="flex flex-wrap items-start justify-between gap-4 rounded-3xl border border-custom-border bg-surface p-6 shadow-sm">
      <div>
        <h1 class="text-2xl font-bold text-text-primary">Penerimaan Barang</h1>
        <p class="mt-1 text-sm text-text-secondary">
          Terima barang dari purchase order dan posting ke ledger stok sebagai PURCHASE_IN.
        </p>
        <p class="mt-1 text-xs text-text-secondary">
          Outlet aktif: {{ activeOutlet ? `${activeOutlet.code} — ${activeOutlet.name}` : '—' }}
          <span v-if="isInventory" class="ml-1 rounded bg-primary/10 px-1.5 py-0.5 font-semibold text-primary">
            Qty-only (tanpa nilai Rp)
          </span>
        </p>
      </div>
      <button
        type="button"
        data-testid="open-gr-create"
        class="rounded-xl bg-primary px-4 py-2.5 text-sm font-bold text-surface"
        @click="openCreate"
      >
        + Penerimaan Barang
      </button>
    </header>

    <div
      v-if="errorText || localError"
      role="alert"
      class="rounded-2xl border border-error/30 bg-error/5 p-4 text-xs font-semibold text-error"
    >
      {{ localError || errorMessage }}
      <span v-if="validationText" class="mt-1 block font-normal">{{ validationText }}</span>
    </div>
    <p
      v-if="notice"
      role="status"
      data-testid="gr-notice"
      class="rounded-2xl border border-success/20 bg-success/5 p-3 text-xs font-semibold text-success"
    >
      {{ notice }}
    </p>

    <section
      v-if="showCreate"
      data-testid="gr-create-panel"
      class="space-y-4 rounded-2xl border border-custom-border bg-surface p-5"
    >
      <div class="flex items-center justify-between">
        <h2 class="text-sm font-bold">Draft Penerimaan Baru</h2>
        <button type="button" class="text-xs text-text-secondary" @click="showCreate = false">Tutup</button>
      </div>

      <div class="grid gap-3 md:grid-cols-3">
        <label class="text-[11px] font-semibold text-text-secondary md:col-span-2">
          Purchase Order
          <select
            v-model="selectedPoId"
            data-testid="gr-po-select"
            aria-label="Purchase order diterima"
            class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm font-normal"
          >
            <option value="">Pilih purchase order</option>
            <option v-for="po in receivablePos" :key="po.id" :value="po.id">
              {{ po.po_number }} — {{ po.supplier?.name ?? 'Supplier' }} ({{ po.status }})
            </option>
          </select>
        </label>
        <label class="text-[11px] font-semibold text-text-secondary">
          Tanggal terima
          <input
            v-model="receivedDate"
            type="date"
            aria-label="Tanggal penerimaan"
            class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm font-normal"
          />
        </label>
        <label class="text-[11px] font-semibold text-text-secondary">
          Nomor surat jalan
          <input
            v-model="deliveryNote"
            aria-label="Nomor surat jalan"
            class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm font-normal"
            placeholder="DN-..."
          />
        </label>
        <label class="text-[11px] font-semibold text-text-secondary md:col-span-2">
          Catatan
          <input
            v-model="notes"
            aria-label="Catatan penerimaan"
            class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm font-normal"
          />
        </label>
      </div>

      <p v-if="receivablePos.length === 0" class="text-xs text-text-secondary">
        Belum ada purchase order berstatus diterbitkan atau diterima sebagian.
      </p>

      <div v-if="receiveRows.length > 0" class="space-y-2">
        <div
          v-for="(row, index) in receiveRows"
          :key="row.purchase_order_item_id"
          class="grid gap-2 rounded-xl border border-custom-border/70 p-3 md:grid-cols-6"
        >
          <div class="text-[11px] md:col-span-2">
            <p class="font-bold text-text-primary">{{ row.name }}</p>
            <p class="font-mono text-text-secondary">{{ row.sku }} · {{ row.unit }}</p>
            <p class="text-text-secondary">
              Pesan {{ row.ordered }} · Sisa {{ row.remaining }}
            </p>
          </div>
          <label class="text-[11px] font-semibold text-text-secondary">
            Diterima
            <input
              v-model="row.received_input_qty"
              :data-testid="`gr-qty-${row.purchase_order_item_id}`"
              :aria-label="`Jumlah diterima baris ${index + 1}`"
              class="mt-1 block w-full rounded-lg border border-white/70 bg-white/70 px-2 py-2 text-sm font-normal"
            />
          </label>
          <label class="text-[11px] font-semibold text-text-secondary">
            Ditolak
            <input
              v-model="row.rejected_input_qty"
              :data-testid="`gr-reject-qty-${row.purchase_order_item_id}`"
              :aria-label="`Jumlah ditolak baris ${index + 1}`"
              class="mt-1 block w-full rounded-lg border border-white/70 bg-white/70 px-2 py-2 text-sm font-normal"
            />
          </label>
          <label class="text-[11px] font-semibold text-text-secondary">
            Alasan tolak
            <select
              v-model="row.reject_reason"
              :aria-label="`Alasan tolak baris ${index + 1}`"
              class="mt-1 block w-full rounded-lg border border-white/70 bg-white/70 px-2 py-2 text-sm font-normal"
              :disabled="Number(row.rejected_input_qty) <= 0"
            >
              <option value="">—</option>
              <option v-for="option in REJECT_REASON_OPTIONS" :key="option.value" :value="option.value">
                {{ option.label }}
              </option>
            </select>
          </label>
          <label class="text-[11px] font-semibold text-text-secondary">
            Catatan tolak
            <input
              v-model="row.reject_notes"
              :aria-label="`Catatan tolak baris ${index + 1}`"
              class="mt-1 block w-full rounded-lg border border-white/70 bg-white/70 px-2 py-2 text-sm font-normal"
              :disabled="Number(row.rejected_input_qty) <= 0"
            />
          </label>
        </div>
      </div>

      <button
        type="button"
        data-testid="gr-submit"
        class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-surface disabled:opacity-50"
        :disabled="isSaving || selectedPoId === ''"
        @click="submitCreate"
      >
        {{ isSaving ? 'Menyimpan...' : 'Simpan Draft Penerimaan' }}
      </button>
    </section>

    <section class="flex flex-wrap items-end gap-3 rounded-2xl border border-white/60 bg-white/40 p-4">
      <label class="text-[11px]">
        <span class="font-semibold text-text-secondary">Status</span>
        <select
          v-model="statusFilter"
          aria-label="Filter status penerimaan barang"
          class="mt-1 block rounded-xl border border-custom-border bg-surface px-3 py-1.5"
        >
          <option value="">Semua</option>
          <option v-for="status in statusOptions" :key="status" :value="status">
            {{ GR_STATUS_LABELS[status] }}
          </option>
        </select>
      </label>
      <label class="min-w-48 flex-1 text-[11px]">
        <span class="font-semibold text-text-secondary">Cari nomor GR</span>
        <input
          v-model="search"
          aria-label="Cari penerimaan barang"
          class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-1.5"
          placeholder="GR-..."
          @keyup.enter="page = 1; load()"
        />
      </label>
      <button
        type="button"
        class="rounded-xl bg-primary px-4 py-2 text-[11px] font-bold text-surface"
        @click="page = 1; load()"
      >
        Terapkan
      </button>
    </section>

    <p v-if="isLoading" class="py-6 text-center text-xs text-text-secondary">Memuat penerimaan barang...</p>

    <section v-else class="overflow-x-auto rounded-2xl border border-white/60 bg-white/40">
      <table class="w-full min-w-[900px] text-left text-xs">
        <thead class="border-b border-custom-border bg-background/60 text-[9px] uppercase text-text-secondary">
          <tr>
            <th class="px-4 py-2">Nomor GR</th>
            <th class="px-4 py-2">PO</th>
            <th class="px-4 py-2">Supplier</th>
            <th class="px-4 py-2">Tanggal</th>
            <th class="px-4 py-2">Status</th>
            <th class="px-4 py-2 text-right">Item</th>
            <th class="px-4 py-2 text-right">Aksi</th>
          </tr>
        </thead>
        <tbody>
          <tr v-if="receipts.length === 0">
            <td colspan="7" class="px-4 py-8 text-center text-text-secondary">Belum ada penerimaan barang.</td>
          </tr>
          <tr
            v-for="receipt in receipts"
            :key="receipt.id"
            :data-testid="`gr-row-${receipt.id}`"
            class="border-t border-custom-border/50"
          >
            <td class="px-4 py-2.5 font-mono font-bold">{{ receipt.gr_number }}</td>
            <td class="px-4 py-2.5">{{ receipt.purchase_order?.po_number ?? `PO #${receipt.purchase_order_id}` }}</td>
            <td class="px-4 py-2.5">{{ receipt.supplier?.name ?? '—' }}</td>
            <td class="px-4 py-2.5">{{ formatDateID(receipt.received_date) }}</td>
            <td class="px-4 py-2.5">
              <span class="rounded-full px-2 py-0.5 text-[10px] font-bold" :class="GR_STATUS_CLASSES[receipt.status]">
                {{ GR_STATUS_LABELS[receipt.status] }}
              </span>
              <span
                v-if="receipt.status === 'posted' && canViewCosts"
                class="ml-1 rounded-full bg-info/10 px-2 py-0.5 text-[10px] font-bold text-info"
              >
                Ledger
              </span>
            </td>
            <td class="px-4 py-2.5 text-right">{{ receipt.items?.length ?? 0 }}</td>
            <td class="px-4 py-2.5 text-right">
              <button
                type="button"
                :data-testid="`gr-detail-${receipt.id}`"
                class="rounded-lg border border-custom-border px-2 py-1 text-[10px] font-semibold"
                @click="openDetail(receipt.id)"
              >
                {{ openReceiverFromRow(receipt.status) ? 'Lihat' : 'Buka' }}
              </button>
            </td>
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
