<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { storeToRefs } from 'pinia';
import { useAuthStore } from '@/shared/stores/authStore';
import { useActiveOutletStore } from '@/shared/stores/activeOutletStore';
import { useGoodsReceiptStore } from '@/features/purchasing/stores/goodsReceiptStore';
import { createIdempotencyKey } from '@/shared/utils/idempotencyKey';
import { formatApiCurrency, formatApiNumber } from '@/features/inventory/shared/utils/inventoryNumber';
import {
  GR_STATUS_CLASSES,
  GR_STATUS_LABELS,
  REJECT_REASON_OPTIONS,
  formatDateID,
  formatDateTimeID,
} from '@/features/purchasing/utils/purchasingDisplay';
import type { GoodsReceiptItem, GoodsReceiptPayload } from '@/features/purchasing/types/purchasing';

interface EditableRow {
  purchase_order_item_id: number;
  raw_material_id: number;
  raw_material_name: string;
  raw_material_sku: string;
  unit_code: string;
  received_input_qty: string;
  rejected_input_qty: string;
  reject_reason: string;
  reject_notes: string;
}

const route = useRoute();
const router = useRouter();
const authStore = useAuthStore();
const outletStore = useActiveOutletStore();
const store = useGoodsReceiptStore();
const { current, isLoading, isSaving, errorMessage, validationErrors } = storeToRefs(store);
const { activeOutlet } = storeToRefs(outletStore);

const role = computed(() => authStore.user?.role ?? null);
const isInventory = computed(() => role.value === 'inventory');
const canViewCosts = computed(() => role.value === 'admin' || role.value === 'manager');
const validationText = computed(() => Object.values(validationErrors.value).flat().join(' '));
const errorText = computed(() => errorMessage.value || validationText.value);

const receiptId = computed(() => Number(route.params.id));
const rows = ref<EditableRow[]>([]);
const headerForm = reactive({
  received_date: '',
  delivery_note_number: '',
  notes: '',
});
const notice = ref<string | null>(null);
const localError = ref<string | null>(null);
const showCancel = ref(false);
const cancelReason = ref('');
const postKey = ref<string | null>(null);
const detailReady = ref(false);

const isDraft = computed(() => current.value?.status === 'draft');
const isPosted = computed(() => current.value?.status === 'posted');

const unitLabel = (item: GoodsReceiptItem): string =>
  item.purchase_unit?.code ?? item.base_unit?.code ?? item.raw_material?.base_unit?.code ?? '';

const syncFromCurrent = (): void => {
  const data = current.value;
  if (!data) {
    rows.value = [];
    return;
  }
  headerForm.received_date = data.received_date;
  headerForm.delivery_note_number = data.delivery_note_number ?? '';
  headerForm.notes = data.notes ?? '';
  rows.value = (data.items ?? []).map((item) => ({
    purchase_order_item_id: item.purchase_order_item_id,
    raw_material_id: item.raw_material_id,
    raw_material_name: item.raw_material?.name ?? `Bahan #${item.raw_material_id}`,
    raw_material_sku: item.raw_material?.sku ?? '—',
    unit_code: unitLabel(item),
    received_input_qty: item.received_input_qty,
    rejected_input_qty: item.rejected_input_qty,
    reject_reason: item.reject_reason ?? '',
    reject_notes: item.reject_notes ?? '',
  }));
};

const load = async (): Promise<void> => {
  localError.value = null;
  detailReady.value = false;
  if (!Number.isFinite(receiptId.value) || receiptId.value <= 0) return;
  const ok = await store.fetchDetail(receiptId.value);
  if (ok) {
    syncFromCurrent();
    detailReady.value = true;
  }
};

const buildPayload = (version: number): GoodsReceiptPayload | null => {
  const items = rows.value.map((row) => ({
    purchase_order_item_id: row.purchase_order_item_id,
    received_input_qty: row.received_input_qty.trim() || '0',
    rejected_input_qty: row.rejected_input_qty.trim() || '0',
    ...(Number(row.rejected_input_qty) > 0
      ? {
          reject_reason: row.reject_reason || null,
          reject_notes: row.reject_notes.trim() || null,
        }
      : { reject_reason: null, reject_notes: null }),
  }));
  for (const item of items) {
    if (Number(item.rejected_input_qty) > 0 && !item.reject_reason) {
      localError.value = 'Alasan tolak wajib diisi untuk jumlah yang ditolak.';
      return null;
    }
  }
  return {
    version,
    received_date: headerForm.received_date || undefined,
    delivery_note_number: headerForm.delivery_note_number.trim() || null,
    notes: headerForm.notes.trim() || null,
    items,
  };
};

const saveDraft = async (): Promise<boolean> => {
  if (!current.value) return false;
  localError.value = null;
  const payload = buildPayload(current.value.version);
  if (!payload) return false;
  const saved = await store.update(current.value.id, payload);
  if (!saved) return false;
  syncFromCurrent();
  postKey.value = null;
  notice.value = 'Draft penerimaan barang disimpan.';
  return true;
};

const postReceipt = async (): Promise<void> => {
  if (!current.value) return;
  localError.value = null;
  // Save latest edits first so posting always uses the persisted draft version.
  const saved = await saveDraft();
  if (!saved || !current.value) return;
  if (postKey.value === null) postKey.value = createIdempotencyKey();
  const result = await store.post(current.value.id, current.value.version, postKey.value);
  if (result) {
    postKey.value = null;
    syncFromCurrent();
    notice.value = 'Penerimaan barang diposting. Stok bahan sudah bertambah.';
  }
};

const confirmCancel = async (): Promise<void> => {
  if (!current.value) return;
  localError.value = null;
  const reason = cancelReason.value.trim();
  if (reason.length < 3) {
    localError.value = 'Alasan pembatalan minimal 3 karakter.';
    return;
  }
  const result = await store.cancel(current.value.id, current.value.version, reason);
  if (result) {
    syncFromCurrent();
    showCancel.value = false;
    cancelReason.value = '';
    notice.value = 'Draft penerimaan barang dibatalkan.';
  }
};

watch(receiptId, () => {
  void load();
});

onMounted(() => {
  void load();
});
</script>

<template>
  <div class="flex flex-col gap-5 pb-12">
    <header class="flex flex-wrap items-start justify-between gap-4 rounded-3xl border border-custom-border bg-surface p-6 shadow-sm">
      <div>
        <button type="button" class="text-[11px] font-semibold text-primary" @click="router.push({ name: 'PurchasingGoodsReceipts' })">
          ← Kembali ke Penerimaan Barang
        </button>
        <h1 class="mt-1 text-2xl font-bold text-text-primary" data-testid="gr-detail-title">
          {{ current?.gr_number ?? 'Penerimaan Barang' }}
        </h1>
        <p class="mt-1 text-xs text-text-secondary">
          PO {{ current?.purchase_order?.po_number ?? '—' }} · Supplier {{ current?.supplier?.name ?? '—' }}
          · Outlet {{ activeOutlet?.code ?? '—' }}
          <span v-if="isInventory" class="ml-1 rounded bg-primary/10 px-1.5 py-0.5 font-semibold text-primary">
            Qty-only (tanpa nilai Rp)
          </span>
        </p>
      </div>
      <span
        v-if="current"
        class="rounded-full px-3 py-1 text-[11px] font-bold"
        :class="GR_STATUS_CLASSES[current.status]"
      >
        {{ GR_STATUS_LABELS[current.status] }}
      </span>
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
      data-testid="gr-detail-notice"
      class="rounded-2xl border border-success/20 bg-success/5 p-3 text-xs font-semibold text-success"
    >
      {{ notice }}
    </p>

    <p v-if="isLoading && !current" class="py-8 text-center text-xs text-text-secondary">Memuat penerimaan barang...</p>

    <template v-if="current && detailReady">
      <section class="grid gap-3 rounded-2xl border border-custom-border bg-surface p-5 md:grid-cols-4">
        <label v-if="isDraft" class="text-[11px] font-semibold text-text-secondary">
          Tanggal terima
          <input
            v-model="headerForm.received_date"
            type="date"
            aria-label="Tanggal penerimaan"
            class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm font-normal"
          />
        </label>
        <div v-else class="text-xs">
          <p class="text-[10px] uppercase text-text-disabled">Tanggal terima</p>
          <p class="mt-1 font-semibold">{{ formatDateID(current.received_date) }}</p>
        </div>
        <label v-if="isDraft" class="text-[11px] font-semibold text-text-secondary md:col-span-2">
          Nomor surat jalan
          <input
            v-model="headerForm.delivery_note_number"
            aria-label="Nomor surat jalan"
            class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm font-normal"
          />
        </label>
        <div v-else class="text-xs md:col-span-2">
          <p class="text-[10px] uppercase text-text-disabled">Nomor surat jalan</p>
          <p class="mt-1 font-semibold">{{ current.delivery_note_number || '—' }}</p>
        </div>
        <label v-if="isDraft" class="text-[11px] font-semibold text-text-secondary md:col-span-4">
          Catatan
          <input
            v-model="headerForm.notes"
            aria-label="Catatan penerimaan"
            class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm font-normal"
          />
        </label>
        <div v-else class="text-xs md:col-span-4">
          <p class="text-[10px] uppercase text-text-disabled">Catatan</p>
          <p class="mt-1">{{ current.notes || '—' }}</p>
        </div>
      </section>

      <section class="overflow-x-auto rounded-2xl border border-custom-border bg-surface p-4">
        <table class="w-full min-w-[820px] text-left text-xs">
          <thead class="border-b border-custom-border text-[9px] uppercase text-text-secondary">
            <tr>
              <th class="px-3 py-2">Bahan</th>
              <th class="px-3 py-2">Diterima</th>
              <th class="px-3 py-2">Ditolak</th>
              <th class="px-3 py-2">Alasan Tolak</th>
              <th v-if="isPosted" class="px-3 py-2 text-right">Qty Dasar</th>
              <th v-if="canViewCosts && isPosted" class="px-3 py-2 text-right">Biaya Baris</th>
              <th v-if="canViewCosts && isPosted" class="px-3 py-2 text-right">Biaya / Satuan Dasar</th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="isDraft">
              <td colspan="4" class="px-3 py-3 text-text-secondary">Draft item</td>
            </tr>
            <template v-if="isDraft">
              <tr v-for="row in rows" :key="row.purchase_order_item_id" class="border-t border-custom-border/50">
                <td class="px-3 py-2">
                  <p class="font-bold">{{ row.raw_material_name }}</p>
                  <p class="font-mono text-[10px] text-text-secondary">{{ row.raw_material_sku }}</p>
                </td>
                <td class="px-3 py-2">
                  <input
                    v-model="row.received_input_qty"
                    :data-testid="`gr-detail-received-${row.purchase_order_item_id}`"
                    :aria-label="`Jumlah diterima ${row.raw_material_name}`"
                    class="w-24 rounded-lg border border-custom-border bg-surface px-2 py-1 text-sm"
                  />
                  <span class="ml-1 text-[10px] text-text-secondary">{{ row.unit_code }}</span>
                </td>
                <td class="px-3 py-2">
                  <input
                    v-model="row.rejected_input_qty"
                    :aria-label="`Jumlah ditolak ${row.raw_material_name}`"
                    class="w-24 rounded-lg border border-custom-border bg-surface px-2 py-1 text-sm"
                  />
                </td>
                <td class="px-3 py-2">
                  <select
                    v-model="row.reject_reason"
                    :aria-label="`Alasan tolak ${row.raw_material_name}`"
                    class="rounded-lg border border-custom-border bg-surface px-2 py-1 text-xs"
                    :disabled="Number(row.rejected_input_qty) <= 0"
                  >
                    <option value="">—</option>
                    <option v-for="option in REJECT_REASON_OPTIONS" :key="option.value" :value="option.value">
                      {{ option.label }}
                    </option>
                  </select>
                </td>
              </tr>
            </template>
            <template v-else>
              <tr v-for="item in current.items" :key="item.id" class="border-t border-custom-border/50">
                <td class="px-3 py-2">
                  <p class="font-bold">{{ item.raw_material?.name ?? `Bahan #${item.raw_material_id}` }}</p>
                  <p class="font-mono text-[10px] text-text-secondary">{{ item.raw_material?.sku ?? '—' }}</p>
                </td>
                <td class="px-3 py-2 font-mono">
                  {{ formatApiNumber(item.received_input_qty, 4) }}
                  <span class="text-[10px] text-text-secondary">{{ unitLabel(item) }}</span>
                </td>
                <td class="px-3 py-2 font-mono">{{ formatApiNumber(item.rejected_input_qty, 4) }}</td>
                <td class="px-3 py-2">
                  {{ item.reject_reason ? (REJECT_REASON_OPTIONS.find((o) => o.value === item.reject_reason)?.label ?? item.reject_reason) : '—' }}
                </td>
                <td v-if="isPosted" class="px-3 py-2 text-right font-mono">
                  {{ formatApiNumber(item.received_base_qty, 4) }}
                  {{ item.base_unit?.code ?? item.raw_material?.base_unit?.code ?? '' }}
                </td>
                <td v-if="canViewCosts && isPosted" class="px-3 py-2 text-right font-mono">
                  {{ formatApiCurrency(item.capitalized_line_cost ?? null, 2) }}
                </td>
                <td v-if="canViewCosts && isPosted" class="px-3 py-2 text-right font-mono">
                  {{ formatApiCurrency(item.unit_cost_base_snapshot ?? null, 4) }}
                </td>
              </tr>
            </template>
          </tbody>
        </table>
      </section>

      <section v-if="isDraft || isPosted" class="flex flex-wrap gap-2">
        <template v-if="isDraft">
          <button
            type="button"
            data-testid="gr-save-draft"
            class="rounded-xl border border-custom-border bg-surface px-4 py-2 text-xs font-bold text-text-primary disabled:opacity-50"
            :disabled="isSaving"
            @click="saveDraft"
          >
            Simpan Draft
          </button>
          <button
            type="button"
            data-testid="gr-post"
            class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-surface disabled:opacity-50"
            :disabled="isSaving"
            @click="postReceipt"
          >
            {{ isSaving ? 'Memproses...' : 'Posting Penerimaan Barang' }}
          </button>
          <button
            type="button"
            data-testid="gr-cancel-open"
            class="rounded-xl border border-error/30 px-4 py-2 text-xs font-bold text-error"
            @click="showCancel = true"
          >
            Batalkan Draft
          </button>
        </template>
        <router-link
          v-if="isPosted"
          to="/inventory/stock-movements"
          class="rounded-xl border border-custom-border bg-surface px-4 py-2 text-xs font-bold text-primary"
        >
          Lihat Stock Movements
        </router-link>
      </section>

      <section
        v-if="showCancel && isDraft"
        data-testid="gr-cancel-panel"
        class="space-y-3 rounded-2xl border border-error/30 bg-error/5 p-5"
      >
        <h2 class="text-sm font-bold text-error">Batalkan Draft Penerimaan</h2>
        <label class="block text-[11px] font-semibold text-text-secondary">
          Alasan pembatalan
          <textarea
            v-model="cancelReason"
            data-testid="gr-cancel-reason"
            aria-label="Alasan pembatalan penerimaan"
            rows="2"
            class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm font-normal"
          />
        </label>
        <div class="flex gap-2">
          <button
            type="button"
            data-testid="gr-cancel-confirm"
            class="rounded-xl bg-error px-4 py-2 text-xs font-bold text-white disabled:opacity-50"
            :disabled="isSaving"
            @click="confirmCancel"
          >
            Konfirmasi Batal
          </button>
          <button
            type="button"
            class="rounded-xl border border-custom-border px-4 py-2 text-xs font-semibold text-text-secondary"
            @click="showCancel = false"
          >
            Tutup
          </button>
        </div>
      </section>

      <section v-if="isPosted" class="rounded-2xl border border-info/20 bg-info/5 p-4 text-xs text-info">
        <p class="font-bold">Pembelian sudah masuk ledger sebagai PURCHASE_IN.</p>
        <p class="mt-1">
          Movement penerimaan barang tidak dapat di-reverse manual dari halaman Stock Movements.
          Koreksi dilakukan melalui alur penerimaan/pembelian.
        </p>
      </section>

      <section v-if="current.events?.length" class="rounded-2xl border border-custom-border bg-surface p-5">
        <h2 class="text-sm font-bold">Riwayat Penerimaan</h2>
        <ul class="mt-3 space-y-2 text-xs text-text-secondary">
          <li v-for="event in current.events" :key="event.id" class="flex flex-wrap justify-between gap-2 border-b border-custom-border/40 pb-2 last:border-0 last:pb-0">
            <span class="font-semibold text-text-primary">{{ event.event_type }}</span>
            <span>{{ formatDateTimeID(event.created_at) }}</span>
            <span v-if="event.payload.reason" class="w-full">Alasan: {{ String(event.payload.reason) }}</span>
          </li>
        </ul>
      </section>
    </template>
  </div>
</template>
