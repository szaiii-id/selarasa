<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { storeToRefs } from 'pinia';
import { useAuthStore } from '@/shared/stores/authStore';
import { useActiveOutletStore } from '@/shared/stores/activeOutletStore';
import MaterialCombobox from '@/features/catalog/modifiers/components/MaterialCombobox.vue';
import { usePurchaseOrderStore } from '@/features/purchasing/stores/purchaseOrderStore';
import { useSupplierStore } from '@/features/purchasing/stores/supplierStore';
import { formatApiCurrency, formatApiNumber } from '@/features/inventory/shared/utils/inventoryNumber';
import {
  PO_STATUS_CLASSES,
  PO_STATUS_LABELS,
  formatDateID,
  formatDateTimeID,
  todayLocalDate,
} from '@/features/purchasing/utils/purchasingDisplay';
import type {
  PurchaseOrder,
  PurchaseOrderPayload,
  PurchaseOrderStatus,
} from '@/features/purchasing/types/purchasing';

interface PoItemRow {
  key: number;
  id?: number;
  raw_material_id: number | '';
  purchase_unit_id: number | '';
  conversion_factor: string;
  ordered_input_qty: string;
  unit_price_gross: string;
  line_discount_total: string;
  notes: string;
}

const authStore = useAuthStore();
const outletStore = useActiveOutletStore();
const store = usePurchaseOrderStore();
const supplierStore = useSupplierStore();
const { orders, meta, isLoading, isSaving, isExporting, errorMessage, validationErrors } =
  storeToRefs(store);
const { suppliers } = storeToRefs(supplierStore);
const { activeOutlet } = storeToRefs(outletStore);

const role = computed(() => authStore.user?.role ?? null);
const canManage = computed(() => role.value === 'admin' || role.value === 'manager');
const validationText = computed(() => Object.values(validationErrors.value).flat().join(' '));
const errorText = computed(() => errorMessage.value || validationText.value);

const search = ref('');
const statusFilter = ref('');
const page = ref(1);
const notice = ref<string | null>(null);
const localError = ref<string | null>(null);

const showForm = ref(false);
const editingId = ref<number | null>(null);
const editingVersion = ref<number | null>(null);
const form = reactive({
  supplier_id: '' as number | '',
  order_date: todayLocalDate(),
  expected_delivery_date: '',
  payment_terms_days_snapshot: '' as number | '',
  tax_treatment: 'non_pkp_capitalize' as 'non_pkp_capitalize' | 'pkp_exclude_from_cost',
  tax_percent_snapshot: '0',
  is_tax_inclusive: false,
  notes: '',
});
const itemRows = ref<PoItemRow[]>([]);
let rowKey = 1;

const detailOrder = ref<PurchaseOrder | null>(null);
const statusOptions = Object.entries(PO_STATUS_LABELS) as Array<[PurchaseOrderStatus, string]>;

const actionMode = ref<'cancel' | 'short-close' | null>(null);
const actionTarget = ref<PurchaseOrder | null>(null);
const actionReason = ref('');

const createRow = (): PoItemRow => ({
  key: rowKey++,
  raw_material_id: '',
  purchase_unit_id: '',
  conversion_factor: '1',
  ordered_input_qty: '1',
  unit_price_gross: '0',
  line_discount_total: '0',
  notes: '',
});

const load = async (): Promise<void> => {
  await store.fetchList({
    page: page.value,
    per_page: 15,
    ...(statusFilter.value ? { status: statusFilter.value } : {}),
    ...(search.value.trim() ? { search: search.value.trim() } : {}),
  });
};

const openCreate = (): void => {
  store.clearErrors();
  localError.value = null;
  notice.value = null;
  detailOrder.value = null;
  editingId.value = null;
  editingVersion.value = null;
  Object.assign(form, {
    supplier_id: suppliers.value.find((supplier) => supplier.is_active)?.id ?? '',
    order_date: todayLocalDate(),
    expected_delivery_date: '',
    payment_terms_days_snapshot: '',
    tax_treatment: 'non_pkp_capitalize',
    tax_percent_snapshot: '0',
    is_tax_inclusive: false,
    notes: '',
  });
  itemRows.value = [createRow()];
  showForm.value = true;
};

const openEdit = async (order: PurchaseOrder): Promise<void> => {
  store.clearErrors();
  localError.value = null;
  notice.value = null;
  const ok = await store.fetchDetail(order.id);
  if (!ok || !store.current) return;
  const data = store.current;
  detailOrder.value = null;
  editingId.value = data.id;
  editingVersion.value = data.version;
  Object.assign(form, {
    supplier_id: data.supplier_id,
    order_date: data.order_date,
    expected_delivery_date: data.expected_delivery_date ?? '',
    payment_terms_days_snapshot: data.payment_terms_days_snapshot ?? '',
    tax_treatment: data.tax_treatment ?? 'non_pkp_capitalize',
    tax_percent_snapshot: data.tax_percent_snapshot ?? '0',
    is_tax_inclusive: Boolean(data.is_tax_inclusive),
    notes: data.notes ?? '',
  });
  itemRows.value = (data.items ?? []).map((item) => ({
    key: rowKey++,
    id: item.id,
    raw_material_id: item.raw_material_id,
    purchase_unit_id: item.purchase_unit_id ?? '',
    conversion_factor: item.conversion_factor_snapshot,
    ordered_input_qty: item.ordered_input_qty,
    unit_price_gross: item.unit_price_gross ?? '0',
    line_discount_total: item.line_discount_total ?? '0',
    notes: item.notes ?? '',
  }));
  if (itemRows.value.length === 0) itemRows.value = [createRow()];
  showForm.value = true;
};

const addRow = (): void => {
  itemRows.value.push(createRow());
};

const removeRow = (key: number): void => {
  if (itemRows.value.length <= 1) return;
  itemRows.value = itemRows.value.filter((row) => row.key !== key);
};

const excludedMaterialIds = computed(() =>
  itemRows.value
    .map((row) => row.raw_material_id)
    .filter((id): id is number => typeof id === 'number'),
);

const submitForm = async (): Promise<void> => {
  localError.value = null;
  if (form.supplier_id === '') {
    localError.value = 'Pilih supplier terlebih dahulu.';
    return;
  }
  const items = [];
  for (const row of itemRows.value) {
    if (row.raw_material_id === '') {
      localError.value = 'Pilih bahan untuk setiap baris purchase order.';
      return;
    }
    if (Number(row.ordered_input_qty) <= 0 || Number(row.unit_price_gross) <= 0) {
      localError.value = 'Jumlah pesan dan harga satuan harus lebih dari 0.';
      return;
    }
    items.push({
      ...(row.id !== undefined ? { id: row.id } : {}),
      raw_material_id: row.raw_material_id,
      ...(row.purchase_unit_id !== '' ? { purchase_unit_id: row.purchase_unit_id } : {}),
      ...(row.conversion_factor.trim() !== '' ? { conversion_factor: row.conversion_factor.trim() } : {}),
      ordered_input_qty: row.ordered_input_qty.trim(),
      unit_price_gross: row.unit_price_gross.trim(),
      line_discount_total: row.line_discount_total.trim() || '0',
      notes: row.notes.trim() || null,
    });
  }
  const payload: PurchaseOrderPayload = {
    supplier_id: form.supplier_id,
    order_date: form.order_date || todayLocalDate(),
    expected_delivery_date: form.expected_delivery_date || null,
    ...(form.payment_terms_days_snapshot !== ''
      ? { payment_terms_days_snapshot: Number(form.payment_terms_days_snapshot) }
      : {}),
    tax_treatment: form.tax_treatment,
    tax_percent_snapshot: form.tax_percent_snapshot || '0',
    is_tax_inclusive: form.is_tax_inclusive,
    notes: form.notes.trim() || null,
    items,
  };

  const saved =
    editingId.value !== null
      ? await store.update(editingId.value, { ...payload, version: editingVersion.value ?? 1 })
      : await store.create(payload);
  if (saved) {
    showForm.value = false;
    notice.value = `Purchase order ${saved.po_number} tersimpan.`;
    await load();
  }
};

const issueOrder = async (order: PurchaseOrder): Promise<void> => {
  localError.value = null;
  const result = await store.issue(order.id, order.version);
  if (result) {
    notice.value = `Purchase order ${result.po_number} diterbitkan.`;
    await load();
  }
};

const openAction = (mode: 'cancel' | 'short-close', order: PurchaseOrder): void => {
  store.clearErrors();
  localError.value = null;
  notice.value = null;
  actionMode.value = mode;
  actionTarget.value = order;
  actionReason.value = '';
};

const confirmAction = async (): Promise<void> => {
  if (!actionTarget.value || !actionMode.value) return;
  const reason = actionReason.value.trim();
  if (reason.length < 3) {
    localError.value = 'Alasan minimal 3 karakter.';
    return;
  }
  const result =
    actionMode.value === 'cancel'
      ? await store.cancel(actionTarget.value.id, actionTarget.value.version, reason)
      : await store.shortClose(actionTarget.value.id, actionTarget.value.version, reason);
  if (result) {
    notice.value =
      actionMode.value === 'cancel'
        ? `Purchase order ${result.po_number} dibatalkan.`
        : `Purchase order ${result.po_number} ditutup kurang.`;
    actionMode.value = null;
    actionTarget.value = null;
    actionReason.value = '';
    await load();
  }
};

const showDetail = async (order: PurchaseOrder): Promise<void> => {
  store.clearErrors();
  localError.value = null;
  showForm.value = false;
  const ok = await store.fetchDetail(order.id);
  if (ok) detailOrder.value = store.current;
};

const exportCsv = async (): Promise<void> => {
  const ok = await store.exportCsv({
    ...(statusFilter.value ? { status: statusFilter.value } : {}),
    ...(search.value.trim() ? { search: search.value.trim() } : {}),
  });
  if (ok) notice.value = 'CSV purchase order diunduh.';
};

const goPage = (next: number): void => {
  if (next < 1 || next > meta.value.last_page) return;
  page.value = next;
  void load();
};

const canCancel = (order: PurchaseOrder): boolean =>
  ['draft', 'issued', 'partially_received'].includes(order.status);
const canShortClose = (order: PurchaseOrder): boolean =>
  ['issued', 'partially_received'].includes(order.status);

onMounted(() => {
  void load();
  void supplierStore.fetchList({ per_page: 100, page: 1, is_active: true });
});
</script>

<template>
  <div class="flex flex-col gap-5 pb-12">
    <header class="flex flex-wrap items-start justify-between gap-4 rounded-3xl border border-custom-border bg-surface p-6 shadow-sm">
      <div>
        <h1 class="text-2xl font-bold text-text-primary">Purchase Order</h1>
        <p class="mt-1 text-sm text-text-secondary">
          Buat, terbitkan, dan pantau purchase order ke supplier.
        </p>
        <p class="mt-1 text-xs text-text-secondary">
          Outlet aktif: {{ activeOutlet ? `${activeOutlet.code} — ${activeOutlet.name}` : '—' }}
          <span v-if="canManage" class="ml-1 rounded bg-primary/10 px-1.5 py-0.5 font-semibold text-primary">
            Admin / Manager
          </span>
        </p>
      </div>
      <div class="flex flex-wrap gap-2">
        <button
          type="button"
          data-testid="po-export"
          class="rounded-xl border border-custom-border bg-surface px-4 py-2.5 text-sm font-bold text-text-secondary disabled:opacity-50"
          :disabled="isExporting"
          @click="exportCsv"
        >
          {{ isExporting ? 'Mengekspor...' : 'Export CSV' }}
        </button>
        <button
          type="button"
          data-testid="open-po-create"
          class="rounded-xl bg-primary px-4 py-2.5 text-sm font-bold text-surface"
          @click="openCreate"
        >
          + Purchase Order
        </button>
      </div>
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
      data-testid="po-notice"
      class="rounded-2xl border border-success/20 bg-success/5 p-3 text-xs font-semibold text-success"
    >
      {{ notice }}
    </p>

    <section
      v-if="showForm"
      data-testid="po-form-panel"
      class="space-y-4 rounded-2xl border border-custom-border bg-surface p-5"
    >
      <div class="flex items-center justify-between">
        <h2 class="text-sm font-bold">{{ editingId === null ? 'Purchase Order Baru' : 'Edit Purchase Order' }}</h2>
        <button type="button" class="text-xs text-text-secondary" @click="showForm = false">Tutup</button>
      </div>
      <div class="grid gap-3 md:grid-cols-4">
        <label class="text-[11px] font-semibold text-text-secondary md:col-span-2">
          Supplier
          <select
            v-model="form.supplier_id"
            data-testid="po-supplier-select"
            aria-label="Supplier purchase order"
            class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm font-normal"
          >
            <option value="">Pilih supplier</option>
            <option v-for="supplier in suppliers" :key="supplier.id" :value="supplier.id">
              {{ supplier.code }} — {{ supplier.name }}
            </option>
          </select>
        </label>
        <label class="text-[11px] font-semibold text-text-secondary">
          Tanggal order
          <input
            v-model="form.order_date"
            type="date"
            aria-label="Tanggal purchase order"
            class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm font-normal"
          />
        </label>
        <label class="text-[11px] font-semibold text-text-secondary">
          Estimasi kirim
          <input
            v-model="form.expected_delivery_date"
            type="date"
            aria-label="Estimasi pengiriman"
            class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm font-normal"
          />
        </label>
        <label class="text-[11px] font-semibold text-text-secondary">
          Termin (hari)
          <input
            v-model.number="form.payment_terms_days_snapshot"
            type="number"
            min="0"
            max="180"
            aria-label="Termin purchase order"
            class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm font-normal"
            placeholder="Ikuti supplier"
          />
        </label>
        <label class="text-[11px] font-semibold text-text-secondary">
          Perlakuan pajak
          <select
            v-model="form.tax_treatment"
            aria-label="Perlakuan pajak"
            class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm font-normal"
          >
            <option value="non_pkp_capitalize">Non-PKP (PPN masuk biaya)</option>
            <option value="pkp_exclude_from_cost">PKP (PPN tidak masuk biaya)</option>
          </select>
        </label>
        <label class="text-[11px] font-semibold text-text-secondary">
          PPN (%)
          <input
            v-model="form.tax_percent_snapshot"
            aria-label="Persentase PPN"
            class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm font-normal"
            placeholder="0"
          />
        </label>
        <label class="flex items-center gap-2 self-end text-xs font-semibold text-text-secondary">
          <input v-model="form.is_tax_inclusive" type="checkbox" aria-label="Harga termasuk PPN" />
          Harga termasuk PPN
        </label>
        <label class="text-[11px] font-semibold text-text-secondary md:col-span-4">
          Catatan
          <input
            v-model="form.notes"
            aria-label="Catatan purchase order"
            class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm font-normal"
          />
        </label>
      </div>

      <div class="space-y-2">
        <div
          v-for="(row, index) in itemRows"
          :key="row.key"
          class="grid gap-2 rounded-xl border border-custom-border/70 p-3 md:grid-cols-8"
        >
          <label class="text-[11px] font-semibold text-text-secondary md:col-span-2">
            Bahan {{ index + 1 }}
            <MaterialCombobox
              v-model="row.raw_material_id"
              :combo-label="`Pilih bahan PO baris ${index + 1}`"
              :excluded-ids="excludedMaterialIds.filter((id) => id !== row.raw_material_id)"
            />
          </label>
          <label class="text-[11px] font-semibold text-text-secondary">
            Qty
            <input
              v-model="row.ordered_input_qty"
              :data-testid="`po-item-qty-${index}`"
              :aria-label="`Jumlah pesan baris ${index + 1}`"
              class="mt-1 block w-full rounded-lg border border-white/70 bg-white/70 px-2 py-2 text-sm font-normal"
            />
          </label>
          <label class="text-[11px] font-semibold text-text-secondary">
            Harga satuan
            <input
              v-model="row.unit_price_gross"
              :data-testid="`po-item-price-${index}`"
              :aria-label="`Harga satuan baris ${index + 1}`"
              class="mt-1 block w-full rounded-lg border border-white/70 bg-white/70 px-2 py-2 text-sm font-normal"
            />
          </label>
          <label class="text-[11px] font-semibold text-text-secondary">
            Faktor
            <input
              v-model="row.conversion_factor"
              :aria-label="`Faktor konversi PO baris ${index + 1}`"
              class="mt-1 block w-full rounded-lg border border-white/70 bg-white/70 px-2 py-2 text-sm font-normal"
            />
          </label>
          <label class="text-[11px] font-semibold text-text-secondary">
            Diskon
            <input
              v-model="row.line_discount_total"
              :aria-label="`Diskon baris ${index + 1}`"
              class="mt-1 block w-full rounded-lg border border-white/70 bg-white/70 px-2 py-2 text-sm font-normal"
            />
          </label>
          <label class="text-[11px] font-semibold text-text-secondary md:col-span-2">
            Catatan
            <input
              v-model="row.notes"
              :aria-label="`Catatan item baris ${index + 1}`"
              class="mt-1 block w-full rounded-lg border border-white/70 bg-white/70 px-2 py-2 text-sm font-normal"
            />
          </label>
          <button
            type="button"
            class="self-end rounded-lg border border-custom-border px-2 py-2 text-xs text-text-secondary disabled:opacity-40 md:col-span-8 md:w-28"
            :disabled="itemRows.length <= 1"
            :aria-label="`Hapus baris PO ${index + 1}`"
            @click="removeRow(row.key)"
          >
            Hapus Baris
          </button>
        </div>
        <div class="flex flex-wrap gap-2">
          <button
            type="button"
            class="rounded-xl border border-dashed border-custom-border px-3 py-1.5 text-xs font-semibold text-text-secondary"
            @click="addRow"
          >
            + Tambah Item
          </button>
          <button
            type="button"
            data-testid="po-submit"
            class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-surface disabled:opacity-50"
            :disabled="isSaving"
            @click="submitForm"
          >
            {{ isSaving ? 'Menyimpan...' : 'Simpan Purchase Order' }}
          </button>
        </div>
      </div>
    </section>

    <section
      v-if="actionMode && actionTarget"
      data-testid="po-action-panel"
      class="space-y-3 rounded-2xl border border-warning/30 bg-warning/5 p-5"
    >
      <h2 class="text-sm font-bold">
        {{ actionMode === 'cancel' ? 'Batalkan' : 'Tutup Kurang' }} {{ actionTarget.po_number }}
      </h2>
      <label class="block text-[11px] font-semibold text-text-secondary">
        Alasan
        <textarea
          v-model="actionReason"
          data-testid="po-action-reason"
          aria-label="Alasan aksi purchase order"
          rows="2"
          class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm font-normal"
        />
      </label>
      <div class="flex gap-2">
        <button
          type="button"
          data-testid="po-action-confirm"
          class="rounded-xl bg-warning px-4 py-2 text-xs font-bold text-white disabled:opacity-50"
          :disabled="isSaving"
          @click="confirmAction"
        >
          Konfirmasi
        </button>
        <button
          type="button"
          class="rounded-xl border border-custom-border px-4 py-2 text-xs font-semibold text-text-secondary"
          @click="actionMode = null; actionTarget = null"
        >
          Batal
        </button>
      </div>
    </section>

    <section
      v-if="detailOrder"
      data-testid="po-detail-panel"
      class="space-y-4 rounded-2xl border border-custom-border bg-surface p-5"
    >
      <div class="flex flex-wrap items-center justify-between gap-2">
        <div>
          <h2 class="text-sm font-bold">{{ detailOrder.po_number }}</h2>
          <p class="text-xs text-text-secondary">
            {{ detailOrder.supplier?.name ?? 'Supplier' }} · {{ formatDateID(detailOrder.order_date) }} ·
            <span class="rounded-full px-2 py-0.5 text-[10px] font-bold" :class="PO_STATUS_CLASSES[detailOrder.status]">
              {{ PO_STATUS_LABELS[detailOrder.status] }}
            </span>
          </p>
        </div>
        <button type="button" class="text-xs text-text-secondary" @click="detailOrder = null">Tutup</button>
      </div>
      <div class="overflow-x-auto">
        <table class="w-full min-w-[680px] text-left text-xs">
          <thead class="border-b border-custom-border text-[9px] uppercase text-text-secondary">
            <tr>
              <th class="py-1.5 pr-3">Bahan</th>
              <th class="py-1.5 pr-3 text-right">Pesan</th>
              <th class="py-1.5 pr-3 text-right">Diterima</th>
              <th class="py-1.5 pr-3 text-right">Sisa</th>
              <th class="py-1.5 pr-3 text-right">Harga</th>
              <th class="py-1.5 text-right">Total Baris</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="item in detailOrder.items" :key="item.id" class="border-t border-custom-border/50">
              <td class="py-2 pr-3">{{ item.raw_material?.name ?? `Bahan #${item.raw_material_id}` }}</td>
              <td class="py-2 pr-3 text-right font-mono">{{ formatApiNumber(item.ordered_input_qty, 4) }}</td>
              <td class="py-2 pr-3 text-right font-mono">{{ formatApiNumber(item.received_input_qty, 4) }}</td>
              <td class="py-2 pr-3 text-right font-mono">{{ formatApiNumber(item.remaining_input_qty, 4) }}</td>
              <td class="py-2 pr-3 text-right font-mono">{{ formatApiCurrency(item.unit_price_gross ?? '0', 2) }}</td>
              <td class="py-2 text-right font-mono">{{ formatApiCurrency(item.line_total_gross ?? '0', 2) }}</td>
            </tr>
          </tbody>
        </table>
      </div>
      <div class="flex flex-wrap gap-3 text-xs">
        <span>Grand total: <strong>{{ formatApiCurrency(detailOrder.grand_total ?? '0', 2) }}</strong></span>
        <span v-if="detailOrder.tax_total">PPN: {{ formatApiCurrency(detailOrder.tax_total, 2) }}</span>
        <span v-if="detailOrder.cancel_reason">Alasan batal: {{ detailOrder.cancel_reason }}</span>
        <span v-if="detailOrder.close_reason">Alasan tutup: {{ detailOrder.close_reason }}</span>
      </div>
      <div v-if="detailOrder.events?.length" class="space-y-1 border-t border-custom-border/60 pt-3">
        <p class="text-[10px] font-bold uppercase text-text-disabled">Riwayat</p>
        <p v-for="event in detailOrder.events" :key="event.id" class="text-[11px] text-text-secondary">
          {{ event.event_type }} · {{ formatDateTimeID(event.created_at) }}
        </p>
      </div>
    </section>

    <section class="flex flex-wrap items-end gap-3 rounded-2xl border border-white/60 bg-white/40 p-4">
      <label class="text-[11px]">
        <span class="font-semibold text-text-secondary">Status</span>
        <select
          v-model="statusFilter"
          aria-label="Filter status purchase order"
          class="mt-1 block rounded-xl border border-custom-border bg-surface px-3 py-1.5"
        >
          <option value="">Semua</option>
          <option v-for="[value, label] in statusOptions" :key="value" :value="value">
            {{ label }}
          </option>
        </select>
      </label>
      <label class="min-w-48 flex-1 text-[11px]">
        <span class="font-semibold text-text-secondary">Cari nomor PO</span>
        <input
          v-model="search"
          aria-label="Cari purchase order"
          class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-1.5"
          placeholder="PO-..."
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

    <p v-if="isLoading" class="py-6 text-center text-xs text-text-secondary">Memuat purchase order...</p>

    <section v-else class="overflow-x-auto rounded-2xl border border-white/60 bg-white/40">
      <table class="w-full min-w-[960px] text-left text-xs">
        <thead class="border-b border-custom-border bg-background/60 text-[9px] uppercase text-text-secondary">
          <tr>
            <th class="px-4 py-2">Nomor PO</th>
            <th class="px-4 py-2">Supplier</th>
            <th class="px-4 py-2">Tanggal</th>
            <th class="px-4 py-2">Status</th>
            <th class="px-4 py-2 text-right">Grand Total</th>
            <th class="px-4 py-2 text-right">Aksi</th>
          </tr>
        </thead>
        <tbody>
          <tr v-if="orders.length === 0">
            <td colspan="6" class="px-4 py-8 text-center text-text-secondary">Belum ada purchase order.</td>
          </tr>
          <tr
            v-for="order in orders"
            :key="order.id"
            :data-testid="`po-row-${order.id}`"
            class="border-t border-custom-border/50"
          >
            <td class="px-4 py-2.5 font-mono font-bold">{{ order.po_number }}</td>
            <td class="px-4 py-2.5">{{ order.supplier?.name ?? '—' }}</td>
            <td class="px-4 py-2.5">{{ formatDateID(order.order_date) }}</td>
            <td class="px-4 py-2.5">
              <span class="rounded-full px-2 py-0.5 text-[10px] font-bold" :class="PO_STATUS_CLASSES[order.status]">
                {{ PO_STATUS_LABELS[order.status] }}
              </span>
            </td>
            <td class="px-4 py-2.5 text-right font-mono">{{ formatApiCurrency(order.grand_total ?? '0', 2) }}</td>
            <td class="px-4 py-2.5 text-right">
              <div class="inline-flex flex-wrap justify-end gap-1">
                <button
                  type="button"
                  class="rounded-lg border border-custom-border px-2 py-1 text-[10px] font-semibold"
                  @click="showDetail(order)"
                >
                  Detail
                </button>
                <button
                  v-if="order.status === 'draft'"
                  type="button"
                  :data-testid="`po-edit-${order.id}`"
                  class="rounded-lg border border-custom-border px-2 py-1 text-[10px] font-semibold"
                  @click="openEdit(order)"
                >
                  Edit
                </button>
                <button
                  v-if="order.status === 'draft'"
                  type="button"
                  :data-testid="`po-issue-${order.id}`"
                  class="rounded-lg border border-success/30 bg-success/10 px-2 py-1 text-[10px] font-semibold text-success"
                  @click="issueOrder(order)"
                >
                  Terbitkan
                </button>
                <button
                  v-if="canCancel(order)"
                  type="button"
                  :data-testid="`po-cancel-${order.id}`"
                  class="rounded-lg border border-error/30 px-2 py-1 text-[10px] font-semibold text-error"
                  @click="openAction('cancel', order)"
                >
                  Batalkan
                </button>
                <button
                  v-if="canShortClose(order)"
                  type="button"
                  :data-testid="`po-short-close-${order.id}`"
                  class="rounded-lg border border-warning/30 px-2 py-1 text-[10px] font-semibold text-warning"
                  @click="openAction('short-close', order)"
                >
                  Tutup Kurang
                </button>
              </div>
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
