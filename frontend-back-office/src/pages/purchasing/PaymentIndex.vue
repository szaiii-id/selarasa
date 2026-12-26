<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { storeToRefs } from 'pinia';
import { useActiveOutletStore } from '@/shared/stores/activeOutletStore';
import { useSupplierPaymentStore } from '@/features/purchasing/stores/supplierPaymentStore';
import { formatApiCurrency } from '@/features/inventory/shared/utils/inventoryNumber';
import {
  PAYMENT_METHOD_LABELS,
  PAYMENT_METHOD_OPTIONS,
  PAYMENT_STATUS_CLASSES,
  PAYMENT_STATUS_LABELS,
  formatDateID,
} from '@/features/purchasing/utils/purchasingDisplay';
import type { SupplierPaymentStatus } from '@/features/purchasing/types/purchasing';

const router = useRouter();
const outletStore = useActiveOutletStore();
const store = useSupplierPaymentStore();
const { payments, meta, isLoading, isSaving, errorMessage, validationErrors } = storeToRefs(store);
const { activeOutlet } = storeToRefs(outletStore);

const validationText = computed(() => Object.values(validationErrors.value).flat().join(' '));
const errorText = computed(() => errorMessage.value || validationText.value);

const statusFilter = ref('');
const methodFilter = ref('');
const search = ref('');
const page = ref(1);
const notice = ref<string | null>(null);
const statusOptions: SupplierPaymentStatus[] = ['posted', 'voided'];
const localError = ref<string | null>(null);
const voidingId = ref<number | null>(null);
const voidReason = ref('');

const load = async (): Promise<void> => {
  await store.fetchList({
    page: page.value,
    per_page: 15,
    ...(statusFilter.value ? { status: statusFilter.value } : {}),
    ...(methodFilter.value ? { payment_method: methodFilter.value } : {}),
    ...(search.value.trim() ? { search: search.value.trim() } : {}),
  });
};

const openVoid = (id: number): void => {
  voidingId.value = id;
  voidReason.value = '';
  localError.value = null;
};

const confirmVoid = async (paymentId: number, version: number): Promise<void> => {
  localError.value = null;
  const reason = voidReason.value.trim();
  if (reason.length < 3) {
    localError.value = 'Alasan pembatalan minimal 3 karakter.';
    return;
  }
  const result = await store.voidPayment(paymentId, version, reason);
  if (result) {
    voidingId.value = null;
    voidReason.value = '';
    notice.value = 'Pembayaran supplier dibatalkan.';
    await load();
  }
};

const goPage = (next: number): void => {
  if (next < 1 || next > meta.value.last_page) return;
  page.value = next;
  void load();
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
        <h1 class="text-2xl font-bold text-text-primary">Pembayaran Supplier</h1>
        <p class="mt-1 text-sm text-text-secondary">
          Daftar pembayaran invoice supplier. Pembayaran baru dicatat dari halaman detail invoice.
        </p>
        <p class="mt-1 text-xs text-text-secondary">
          Outlet aktif: {{ activeOutlet ? `${activeOutlet.code} — ${activeOutlet.name}` : '—' }}
        </p>
      </div>
      <router-link
        to="/purchasing/invoices"
        class="rounded-xl border border-custom-border bg-surface px-4 py-2.5 text-sm font-bold text-primary"
      >
        Buka Invoice Supplier
      </router-link>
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
      data-testid="payment-notice"
      class="rounded-2xl border border-success/20 bg-success/5 p-3 text-xs font-semibold text-success"
    >
      {{ notice }}
    </p>

    <section class="flex flex-wrap items-end gap-3 rounded-2xl border border-white/60 bg-white/40 p-4">
      <label class="text-[11px]">
        <span class="font-semibold text-text-secondary">Status</span>
        <select
          v-model="statusFilter"
          aria-label="Filter status pembayaran"
          class="mt-1 block rounded-xl border border-custom-border bg-surface px-3 py-1.5"
        >
          <option value="">Semua</option>
          <option v-for="status in statusOptions" :key="status" :value="status">
            {{ PAYMENT_STATUS_LABELS[status] }}
          </option>
        </select>
      </label>
      <label class="text-[11px]">
        <span class="font-semibold text-text-secondary">Metode</span>
        <select
          v-model="methodFilter"
          aria-label="Filter metode pembayaran"
          class="mt-1 block rounded-xl border border-custom-border bg-surface px-3 py-1.5"
        >
          <option value="">Semua</option>
          <option v-for="option in PAYMENT_METHOD_OPTIONS" :key="option.value" :value="option.value">
            {{ option.label }}
          </option>
        </select>
      </label>
      <label class="min-w-48 flex-1 text-[11px]">
        <span class="font-semibold text-text-secondary">Cari referensi / invoice</span>
        <input
          v-model="search"
          aria-label="Cari pembayaran supplier"
          class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-1.5"
          placeholder="TRX-... / INV-..."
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

    <p v-if="isLoading" class="py-6 text-center text-xs text-text-secondary">Memuat pembayaran supplier...</p>

    <section v-else class="overflow-x-auto rounded-2xl border border-white/60 bg-white/40">
      <table class="w-full min-w-[1020px] text-left text-xs">
        <thead class="border-b border-custom-border bg-background/60 text-[9px] uppercase text-text-secondary">
          <tr>
            <th class="px-4 py-2">Invoice</th>
            <th class="px-4 py-2">Supplier</th>
            <th class="px-4 py-2 text-right">Jumlah</th>
            <th class="px-4 py-2">Metode</th>
            <th class="px-4 py-2">Tanggal</th>
            <th class="px-4 py-2">Referensi</th>
            <th class="px-4 py-2">Status</th>
            <th class="px-4 py-2 text-right">Aksi</th>
          </tr>
        </thead>
        <tbody>
          <tr v-if="payments.length === 0">
            <td colspan="8" class="px-4 py-8 text-center text-text-secondary">Belum ada pembayaran supplier.</td>
          </tr>
          <template v-for="payment in payments" :key="payment.id">
            <tr :data-testid="`payment-row-${payment.id}`" class="border-t border-custom-border/50">
              <td class="px-4 py-2.5 font-mono font-bold">
                <button
                  v-if="payment.invoice"
                  type="button"
                  class="text-primary hover:underline"
                  @click="openInvoice(payment.supplier_invoice_id)"
                >
                  {{ payment.invoice.invoice_number }}
                </button>
                <span v-else>#{{ payment.supplier_invoice_id }}</span>
              </td>
              <td class="px-4 py-2.5">{{ payment.supplier?.name ?? '—' }}</td>
              <td class="px-4 py-2.5 text-right font-mono">{{ formatApiCurrency(payment.amount, 2) }}</td>
              <td class="px-4 py-2.5">{{ PAYMENT_METHOD_LABELS[payment.payment_method] ?? payment.payment_method }}</td>
              <td class="px-4 py-2.5">{{ formatDateID(payment.payment_date) }}</td>
              <td class="px-4 py-2.5">{{ payment.reference_number || '—' }}</td>
              <td class="px-4 py-2.5">
                <span
                  class="rounded-full px-2 py-0.5 text-[10px] font-bold"
                  :class="PAYMENT_STATUS_CLASSES[payment.status]"
                >
                  {{ PAYMENT_STATUS_LABELS[payment.status] }}
                </span>
                <p v-if="payment.void_reason" class="mt-1 text-[10px] text-error">{{ payment.void_reason }}</p>
              </td>
              <td class="px-4 py-2.5 text-right">
                <button
                  v-if="payment.status === 'posted'"
                  type="button"
                  :data-testid="`payment-void-open-${payment.id}`"
                  class="rounded-lg border border-error/30 px-2 py-1 text-[10px] font-semibold text-error"
                  @click="openVoid(payment.id)"
                >
                  Batalkan
                </button>
              </td>
            </tr>
            <tr v-if="voidingId === payment.id" class="bg-error/5">
              <td colspan="8" class="px-4 py-3">
                <div class="flex flex-wrap items-center gap-2">
                  <textarea
                    v-model="voidReason"
                    data-testid="payment-void-reason"
                    aria-label="Alasan pembatalan pembayaran"
                    rows="2"
                    class="min-w-60 flex-1 rounded-lg border border-custom-border bg-surface px-2 py-1 text-sm"
                    placeholder="Alasan pembatalan (min. 3 karakter)"
                  />
                  <button
                    type="button"
                    data-testid="payment-void-confirm"
                    class="rounded-lg bg-error px-3 py-1.5 text-[11px] font-bold text-white disabled:opacity-50"
                    :disabled="isSaving"
                    @click="confirmVoid(payment.id, payment.version)"
                  >
                    Konfirmasi Batal
                  </button>
                  <button
                    type="button"
                    class="rounded-lg border border-custom-border px-3 py-1.5 text-[11px] font-semibold text-text-secondary"
                    @click="voidingId = null"
                  >
                    Tutup
                  </button>
                </div>
              </td>
            </tr>
          </template>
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
