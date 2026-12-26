<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { storeToRefs } from 'pinia';
import { useAuthStore } from '@/shared/stores/authStore';
import { useActiveOutletStore } from '@/shared/stores/activeOutletStore';
import { useSupplierInvoiceStore } from '@/features/purchasing/stores/supplierInvoiceStore';
import { formatApiCurrency, formatApiNumber } from '@/features/inventory/shared/utils/inventoryNumber';
import {
  INVOICE_STATUS_CLASSES,
  INVOICE_STATUS_LABELS,
  formatDateID,
  todayLocalDate,
} from '@/features/purchasing/utils/purchasingDisplay';
import type {
  PurchaseOrder,
  SupplierInvoicePayload,
  SupplierInvoiceStatus,
} from '@/features/purchasing/types/purchasing';

interface InvoiceLineRow {
  purchase_order_item_id: number;
  name: string;
  sku: string;
  available: string;
  po_unit_price: string;
  billed_input_qty: string;
  unit_price_gross: string;
  line_discount_total: string;
}

const router = useRouter();
const authStore = useAuthStore();
const outletStore = useActiveOutletStore();
const store = useSupplierInvoiceStore();
const { invoices, orderOptions, meta, isLoading, isSaving, isExporting, errorMessage, validationErrors } =
  storeToRefs(store);
const { activeOutlet } = storeToRefs(outletStore);

const role = computed(() => authStore.user?.role ?? null);
const isManager = computed(() => role.value === 'admin' || role.value === 'manager');
const validationText = computed(() => Object.values(validationErrors.value).flat().join(' '));
const errorText = computed(() => errorMessage.value || validationText.value);

const statusFilter = ref('');
const search = ref('');
const page = ref(1);
const notice = ref<string | null>(null);
const statusOptions: SupplierInvoiceStatus[] = ['unpaid', 'partially_paid', 'paid', 'voided'];
const localError = ref<string | null>(null);

const showForm = ref(false);
const form = reactive({
  purchase_order_id: '' as number | '',
  invoice_number: '',
  invoice_date: todayLocalDate(),
  due_date: '',
  variance_reason: '',
  notes: '',
});
const lineRows = ref<InvoiceLineRow[]>([]);

const selectedPo = computed<PurchaseOrder | null>(() =>
  form.purchase_order_id === ''
    ? null
    : orderOptions.value.find((order) => order.id === form.purchase_order_id) ?? null,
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
  showForm.value = true;
  if (orderOptions.value.length === 0) {
    await store.fetchOrderOptions();
  }
  Object.assign(form, {
    purchase_order_id: orderOptions.value[0]?.id ?? '',
    invoice_number: '',
    invoice_date: todayLocalDate(),
    due_date: '',
    variance_reason: '',
    notes: '',
  });
  lineRows.value = buildLines(selectedPo.value);
};

const buildLines = (po: PurchaseOrder | null): InvoiceLineRow[] => {
  if (!po?.items) return [];
  return po.items
    .filter((item) => Number(item.available_to_invoice_qty) > 0)
    .map((item) => ({
      purchase_order_item_id: item.id,
      name: item.raw_material?.name ?? `Bahan #${item.raw_material_id}`,
      sku: item.raw_material?.sku ?? '—',
      available: item.available_to_invoice_qty,
      po_unit_price: item.unit_price_gross ?? '0',
      billed_input_qty: item.available_to_invoice_qty,
      unit_price_gross: item.unit_price_gross ?? '',
      line_discount_total: '',
    }));
};

watch(selectedPo, (po) => {
  if (showForm.value) {
    lineRows.value = buildLines(po);
  }
});

const submitForm = async (): Promise<void> => {
  localError.value = null;
  if (form.purchase_order_id === '') {
    localError.value = 'Pilih purchase order terlebih dahulu.';
    return;
  }
  if (form.invoice_number.trim() === '') {
    localError.value = 'Nomor invoice supplier wajib diisi.';
    return;
  }
  const items = [];
  for (const row of lineRows.value) {
    const qty = row.billed_input_qty.trim();
    if (qty === '' || Number(qty) <= 0) continue;
    items.push({
      purchase_order_item_id: row.purchase_order_item_id,
      billed_input_qty: qty,
      ...(row.unit_price_gross.trim() !== ''
        ? { unit_price_gross: row.unit_price_gross.trim() }
        : {}),
      ...(row.line_discount_total.trim() !== ''
        ? { line_discount_total: row.line_discount_total.trim() }
        : {}),
    });
  }
  if (items.length === 0) {
    localError.value = 'Minimal satu item harus memiliki jumlah ditagihkan lebih dari 0.';
    return;
  }
  const payload: SupplierInvoicePayload = {
    purchase_order_id: form.purchase_order_id,
    invoice_number: form.invoice_number.trim(),
    invoice_date: form.invoice_date || todayLocalDate(),
    ...(form.due_date.trim() !== '' ? { due_date: form.due_date.trim() } : {}),
    variance_reason: form.variance_reason.trim() || null,
    notes: form.notes.trim() || null,
    items,
  };
  const created = await store.create(payload);
  if (created) {
    showForm.value = false;
    await router.push({ name: 'PurchasingInvoiceDetail', params: { id: created.id } });
  }
};

const exportCsv = async (): Promise<void> => {
  const ok = await store.exportCsv({
    ...(statusFilter.value ? { status: statusFilter.value } : {}),
    ...(search.value.trim() ? { search: search.value.trim() } : {}),
  });
  if (ok) notice.value = 'CSV invoice supplier diunduh.';
};

const openDetail = (id: number): void => {
  void router.push({ name: 'PurchasingInvoiceDetail', params: { id } });
};

const goPage = (next: number): void => {
  if (next < 1 || next > meta.value.last_page) return;
  page.value = next;
  void load();
};

onMounted(() => {
  void load();
  void store.fetchOrderOptions();
});
</script>

<template>
  <div class="flex flex-col gap-5 pb-12">
    <header class="flex flex-wrap items-start justify-between gap-4 rounded-3xl border border-custom-border bg-surface p-6 shadow-sm">
      <div>
        <h1 class="text-2xl font-bold text-text-primary">Invoice Supplier</h1>
        <p class="mt-1 text-sm text-text-secondary">
          Catat tagihan supplier berdasarkan barang yang sudah diterima (3-way match) dan pantau pembayarannya.
        </p>
        <p class="mt-1 text-xs text-text-secondary">
          Outlet aktif: {{ activeOutlet ? `${activeOutlet.code} — ${activeOutlet.name}` : '—' }}
          <span v-if="isManager" class="ml-1 rounded bg-primary/10 px-1.5 py-0.5 font-semibold text-primary">
            Admin / Manager
          </span>
        </p>
      </div>
      <div class="flex flex-wrap gap-2">
        <button
          type="button"
          data-testid="invoice-export"
          class="rounded-xl border border-custom-border bg-surface px-4 py-2.5 text-sm font-bold text-text-secondary disabled:opacity-50"
          :disabled="isExporting"
          @click="exportCsv"
        >
          {{ isExporting ? 'Mengekspor...' : 'Export CSV' }}
        </button>
        <button
          type="button"
          data-testid="open-invoice-create"
          class="rounded-xl bg-primary px-4 py-2.5 text-sm font-bold text-surface"
          @click="openCreate"
        >
          + Invoice Supplier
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
      data-testid="invoice-notice"
      class="rounded-2xl border border-success/20 bg-success/5 p-3 text-xs font-semibold text-success"
    >
      {{ notice }}
    </p>

    <section
      v-if="showForm"
      data-testid="invoice-form-panel"
      class="space-y-4 rounded-2xl border border-custom-border bg-surface p-5"
    >
      <div class="flex items-center justify-between">
        <h2 class="text-sm font-bold">Invoice Supplier Baru</h2>
        <button type="button" class="text-xs text-text-secondary" @click="showForm = false">Tutup</button>
      </div>
      <div class="grid gap-3 md:grid-cols-3">
        <label class="text-[11px] font-semibold text-text-secondary md:col-span-2">
          Purchase Order
          <select
            v-model="form.purchase_order_id"
            data-testid="invoice-po-select"
            aria-label="Purchase order invoice"
            class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm font-normal"
          >
            <option value="">Pilih purchase order</option>
            <option v-for="order in orderOptions" :key="order.id" :value="order.id">
              {{ order.po_number }} — {{ order.supplier?.name ?? 'Supplier' }}
            </option>
          </select>
        </label>
        <label class="text-[11px] font-semibold text-text-secondary">
          Nomor invoice
          <input
            v-model="form.invoice_number"
            data-testid="invoice-number-input"
            aria-label="Nomor invoice supplier"
            class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm font-normal"
            placeholder="INV-SUP-001"
          />
        </label>
        <label class="text-[11px] font-semibold text-text-secondary">
          Tanggal invoice
          <input
            v-model="form.invoice_date"
            type="date"
            aria-label="Tanggal invoice"
            class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm font-normal"
          />
        </label>
        <label class="text-[11px] font-semibold text-text-secondary">
          Jatuh tempo (opsional)
          <input
            v-model="form.due_date"
            type="date"
            aria-label="Tanggal jatuh tempo"
            class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm font-normal"
          />
        </label>
        <label class="text-[11px] font-semibold text-text-secondary">
          Alasan selisih harga
          <input
            v-model="form.variance_reason"
            aria-label="Alasan selisih harga"
            class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm font-normal"
            placeholder="Wajib jika harga beda dari PO"
          />
        </label>
        <label class="text-[11px] font-semibold text-text-secondary md:col-span-3">
          Catatan
          <input
            v-model="form.notes"
            aria-label="Catatan invoice"
            class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm font-normal"
          />
        </label>
      </div>

      <p v-if="orderOptions.length === 0" class="text-xs text-text-secondary">
        Belum ada purchase order dengan sisa kuantitas yang bisa ditagihkan.
      </p>

      <div v-if="lineRows.length > 0" class="space-y-2">
        <div
          v-for="row in lineRows"
          :key="row.purchase_order_item_id"
          class="grid gap-2 rounded-xl border border-custom-border/70 p-3 md:grid-cols-5"
        >
          <div class="text-[11px] md:col-span-2">
            <p class="font-bold text-text-primary">{{ row.name }}</p>
            <p class="font-mono text-text-secondary">{{ row.sku }}</p>
            <p class="text-text-secondary">
              Tersedia {{ formatApiNumber(row.available, 4) }} · Harga PO {{ formatApiCurrency(row.po_unit_price, 2) }}
            </p>
          </div>
          <label class="text-[11px] font-semibold text-text-secondary">
            Ditagihkan
            <input
              v-model="row.billed_input_qty"
              :data-testid="`invoice-line-qty-${row.purchase_order_item_id}`"
              :aria-label="`Jumlah ditagihkan ${row.name}`"
              class="mt-1 block w-full rounded-lg border border-white/70 bg-white/70 px-2 py-2 text-sm font-normal"
            />
          </label>
          <label class="text-[11px] font-semibold text-text-secondary">
            Harga satuan
            <input
              v-model="row.unit_price_gross"
              :data-testid="`invoice-line-price-${row.purchase_order_item_id}`"
              :aria-label="`Harga tagih ${row.name}`"
              class="mt-1 block w-full rounded-lg border border-white/70 bg-white/70 px-2 py-2 text-sm font-normal"
            />
          </label>
          <label class="text-[11px] font-semibold text-text-secondary">
            Diskon baris
            <input
              v-model="row.line_discount_total"
              :aria-label="`Diskon tagihan ${row.name}`"
              class="mt-1 block w-full rounded-lg border border-white/70 bg-white/70 px-2 py-2 text-sm font-normal"
              placeholder="0"
            />
          </label>
        </div>
      </div>

      <button
        type="button"
        data-testid="invoice-submit"
        class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-surface disabled:opacity-50"
        :disabled="isSaving || form.purchase_order_id === ''"
        @click="submitForm"
      >
        {{ isSaving ? 'Menyimpan...' : 'Simpan Invoice' }}
      </button>
    </section>

    <section class="flex flex-wrap items-end gap-3 rounded-2xl border border-white/60 bg-white/40 p-4">
      <label class="text-[11px]">
        <span class="font-semibold text-text-secondary">Status</span>
        <select
          v-model="statusFilter"
          aria-label="Filter status invoice"
          class="mt-1 block rounded-xl border border-custom-border bg-surface px-3 py-1.5"
        >
          <option value="">Semua</option>
          <option v-for="status in statusOptions" :key="status" :value="status">
            {{ INVOICE_STATUS_LABELS[status] }}
          </option>
        </select>
      </label>
      <label class="min-w-48 flex-1 text-[11px]">
        <span class="font-semibold text-text-secondary">Cari nomor invoice</span>
        <input
          v-model="search"
          aria-label="Cari invoice supplier"
          class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-1.5"
          placeholder="INV-..."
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

    <p v-if="isLoading" class="py-6 text-center text-xs text-text-secondary">Memuat invoice supplier...</p>

    <section v-else class="overflow-x-auto rounded-2xl border border-white/60 bg-white/40">
      <table class="w-full min-w-[1080px] text-left text-xs">
        <thead class="border-b border-custom-border bg-background/60 text-[9px] uppercase text-text-secondary">
          <tr>
            <th class="px-4 py-2">Nomor Invoice</th>
            <th class="px-4 py-2">Supplier</th>
            <th class="px-4 py-2">PO</th>
            <th class="px-4 py-2">Tgl Invoice</th>
            <th class="px-4 py-2">Jatuh Tempo</th>
            <th class="px-4 py-2">Status</th>
            <th class="px-4 py-2 text-right">Grand Total</th>
            <th class="px-4 py-2 text-right">Dibayar</th>
            <th class="px-4 py-2 text-right">Sisa</th>
            <th class="px-4 py-2 text-right">Aksi</th>
          </tr>
        </thead>
        <tbody>
          <tr v-if="invoices.length === 0">
            <td colspan="10" class="px-4 py-8 text-center text-text-secondary">Belum ada invoice supplier.</td>
          </tr>
          <tr
            v-for="invoice in invoices"
            :key="invoice.id"
            :data-testid="`invoice-row-${invoice.id}`"
            class="border-t border-custom-border/50"
          >
            <td class="px-4 py-2.5 font-mono font-bold">{{ invoice.invoice_number }}</td>
            <td class="px-4 py-2.5">{{ invoice.supplier?.name ?? '—' }}</td>
            <td class="px-4 py-2.5 font-mono">{{ invoice.purchase_order?.po_number ?? '—' }}</td>
            <td class="px-4 py-2.5">{{ formatDateID(invoice.invoice_date) }}</td>
            <td class="px-4 py-2.5">{{ formatDateID(invoice.due_date) }}</td>
            <td class="px-4 py-2.5">
              <span
                class="rounded-full px-2 py-0.5 text-[10px] font-bold"
                :class="INVOICE_STATUS_CLASSES[invoice.status]"
              >
                {{ INVOICE_STATUS_LABELS[invoice.status] }}
              </span>
            </td>
            <td class="px-4 py-2.5 text-right font-mono">{{ formatApiCurrency(invoice.grand_total, 2) }}</td>
            <td class="px-4 py-2.5 text-right font-mono">{{ formatApiCurrency(invoice.paid_amount, 2) }}</td>
            <td class="px-4 py-2.5 text-right font-mono">{{ formatApiCurrency(invoice.remaining_amount, 2) }}</td>
            <td class="px-4 py-2.5 text-right">
              <button
                type="button"
                :data-testid="`invoice-detail-${invoice.id}`"
                class="rounded-lg border border-custom-border px-2 py-1 text-[10px] font-semibold"
                @click="openDetail(invoice.id)"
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
