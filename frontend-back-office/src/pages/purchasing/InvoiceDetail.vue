<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { storeToRefs } from 'pinia';
import { useActiveOutletStore } from '@/shared/stores/activeOutletStore';
import { useSupplierInvoiceStore } from '@/features/purchasing/stores/supplierInvoiceStore';
import { useSupplierPaymentStore } from '@/features/purchasing/stores/supplierPaymentStore';
import { createIdempotencyKey } from '@/shared/utils/idempotencyKey';
import { formatApiCurrency, formatApiNumber } from '@/features/inventory/shared/utils/inventoryNumber';
import {
  INVOICE_STATUS_CLASSES,
  INVOICE_STATUS_LABELS,
  PAYMENT_METHOD_LABELS,
  PAYMENT_METHOD_OPTIONS,
  PAYMENT_STATUS_CLASSES,
  PAYMENT_STATUS_LABELS,
  formatDateID,
  formatDateTimeID,
  todayLocalDate,
} from '@/features/purchasing/utils/purchasingDisplay';
import type { SupplierPaymentPayload } from '@/features/purchasing/types/purchasing';

const route = useRoute();
const router = useRouter();
const outletStore = useActiveOutletStore();
const invoiceStore = useSupplierInvoiceStore();
const paymentStore = useSupplierPaymentStore();
const { current, isLoading, isSaving, errorMessage, validationErrors } = storeToRefs(invoiceStore);
const { isSaving: isPaymentSaving, errorMessage: paymentErrorMessage, validationErrors: paymentValidation } =
  storeToRefs(paymentStore);
const { activeOutlet } = storeToRefs(outletStore);

const invoiceId = computed(() => Number(route.params.id));
const validationText = computed(() =>
  [...Object.values(validationErrors.value).flat(), ...Object.values(paymentValidation.value).flat()].join(' '),
);
const combinedError = computed(() => errorMessage.value || paymentErrorMessage.value || null);

const notice = ref<string | null>(null);
const localError = ref<string | null>(null);
const showVoidInvoice = ref(false);
const voidInvoiceReason = ref('');
const paymentKey = ref<string | null>(null);
const paymentForm = reactive({
  amount: '',
  payment_method: 'bank_transfer',
  payment_date: todayLocalDate(),
  reference_number: '',
  notes: '',
});
const voidingPaymentId = ref<number | null>(null);
const voidPaymentReason = ref('');
const detailReady = ref(false);

const canVoidInvoice = computed(
  () =>
    current.value !== null &&
    current.value.status !== 'voided' &&
    Number(current.value.paid_amount) === 0,
);
const canAddPayment = computed(
  () =>
    current.value !== null &&
    (current.value.status === 'unpaid' || current.value.status === 'partially_paid'),
);

const syncPaymentAmount = (): void => {
  if (current.value) {
    paymentForm.amount = current.value.remaining_amount;
    paymentForm.payment_date = todayLocalDate();
  }
};

const load = async (): Promise<void> => {
  localError.value = null;
  detailReady.value = false;
  if (!Number.isFinite(invoiceId.value) || invoiceId.value <= 0) return;
  const ok = await invoiceStore.fetchDetail(invoiceId.value);
  if (ok) {
    syncPaymentAmount();
    showVoidInvoice.value = false;
    voidingPaymentId.value = null;
    detailReady.value = true;
  }
};

const submitPayment = async (): Promise<void> => {
  if (!current.value) return;
  localError.value = null;
  if (paymentForm.amount.trim() === '' || Number(paymentForm.amount) <= 0) {
    localError.value = 'Jumlah pembayaran harus lebih dari 0.';
    return;
  }
  if (paymentKey.value === null) paymentKey.value = createIdempotencyKey();
  const payload: SupplierPaymentPayload = {
    amount: paymentForm.amount.trim(),
    payment_method: paymentForm.payment_method,
    payment_date: paymentForm.payment_date || todayLocalDate(),
    reference_number: paymentForm.reference_number.trim() || null,
    notes: paymentForm.notes.trim() || null,
  };
  const payment = await paymentStore.create(current.value.id, payload, paymentKey.value);
  if (payment) {
    paymentKey.value = null;
    paymentForm.reference_number = '';
    paymentForm.notes = '';
    notice.value = `Pembayaran ${formatApiCurrency(payment.amount, 2)} tercatat.`;
    await load();
  }
};

const confirmVoidInvoice = async (): Promise<void> => {
  if (!current.value) return;
  localError.value = null;
  const reason = voidInvoiceReason.value.trim();
  if (reason.length < 3) {
    localError.value = 'Alasan pembatalan invoice minimal 3 karakter.';
    return;
  }
  const result = await invoiceStore.voidInvoice(current.value.id, current.value.version, reason);
  if (result) {
    showVoidInvoice.value = false;
    voidInvoiceReason.value = '';
    notice.value = `Invoice ${result.invoice_number} dibatalkan.`;
    syncPaymentAmount();
  }
};

const openVoidPayment = (paymentId: number): void => {
  voidingPaymentId.value = paymentId;
  voidPaymentReason.value = '';
};

const confirmVoidPayment = async (): Promise<void> => {
  if (!current.value || voidingPaymentId.value === null) return;
  localError.value = null;
  const payment = current.value.payments?.find((row) => row.id === voidingPaymentId.value);
  if (!payment) return;
  const reason = voidPaymentReason.value.trim();
  if (reason.length < 3) {
    localError.value = 'Alasan pembatalan pembayaran minimal 3 karakter.';
    return;
  }
  const result = await paymentStore.voidPayment(payment.id, payment.version, reason);
  if (result) {
    notice.value = `Pembayaran ${formatApiCurrency(payment.amount, 2)} dibatalkan.`;
    voidingPaymentId.value = null;
    voidPaymentReason.value = '';
    await load();
  }
};

watch(invoiceId, () => {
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
        <button type="button" class="text-[11px] font-semibold text-primary" @click="router.push({ name: 'PurchasingInvoices' })">
          ← Kembali ke Invoice Supplier
        </button>
        <h1 class="mt-1 text-2xl font-bold text-text-primary" data-testid="invoice-detail-title">
          {{ current?.invoice_number ?? 'Invoice Supplier' }}
        </h1>
        <p class="mt-1 text-xs text-text-secondary">
          Supplier {{ current?.supplier?.name ?? '—' }} · PO {{ current?.purchase_order?.po_number ?? '—' }}
          · Outlet {{ activeOutlet?.code ?? '—' }}
        </p>
      </div>
      <span
        v-if="current"
        class="rounded-full px-3 py-1 text-[11px] font-bold"
        :class="INVOICE_STATUS_CLASSES[current.status]"
      >
        {{ INVOICE_STATUS_LABELS[current.status] }}
      </span>
    </header>

    <div
      v-if="combinedError || localError || validationText"
      role="alert"
      class="rounded-2xl border border-error/30 bg-error/5 p-4 text-xs font-semibold text-error"
    >
      {{ localError || combinedError }}
      <span v-if="validationText" class="mt-1 block font-normal">{{ validationText }}</span>
    </div>
    <p
      v-if="notice"
      role="status"
      data-testid="invoice-detail-notice"
      class="rounded-2xl border border-success/20 bg-success/5 p-3 text-xs font-semibold text-success"
    >
      {{ notice }}
    </p>

    <p v-if="isLoading && !current" class="py-8 text-center text-xs text-text-secondary">Memuat invoice supplier...</p>

    <template v-if="current && detailReady">
      <section class="grid gap-3 rounded-2xl border border-custom-border bg-surface p-5 md:grid-cols-4">
        <div class="text-xs">
          <p class="text-[10px] uppercase text-text-disabled">Tanggal invoice</p>
          <p class="mt-1 font-semibold">{{ formatDateID(current.invoice_date) }}</p>
        </div>
        <div class="text-xs">
          <p class="text-[10px] uppercase text-text-disabled">Jatuh tempo</p>
          <p class="mt-1 font-semibold">{{ formatDateID(current.due_date) }}</p>
        </div>
        <div class="text-xs">
          <p class="text-[10px] uppercase text-text-disabled">Grand total</p>
          <p class="mt-1 font-mono font-bold">{{ formatApiCurrency(current.grand_total, 2) }}</p>
        </div>
        <div class="text-xs">
          <p class="text-[10px] uppercase text-text-disabled">Sisa tagihan</p>
          <p class="mt-1 font-mono font-bold text-primary">{{ formatApiCurrency(current.remaining_amount, 2) }}</p>
        </div>
        <div class="text-xs">
          <p class="text-[10px] uppercase text-text-disabled">DPP</p>
          <p class="mt-1 font-mono">{{ formatApiCurrency(current.dpp_total, 2) }}</p>
        </div>
        <div class="text-xs">
          <p class="text-[10px] uppercase text-text-disabled">PPN</p>
          <p class="mt-1 font-mono">{{ formatApiCurrency(current.tax_total, 2) }}</p>
        </div>
        <div class="text-xs">
          <p class="text-[10px] uppercase text-text-disabled">Dibayar</p>
          <p class="mt-1 font-mono">{{ formatApiCurrency(current.paid_amount, 2) }}</p>
        </div>
        <div class="text-xs">
          <p class="text-[10px] uppercase text-text-disabled">Selisih harga (sebelum PPN)</p>
          <p class="mt-1 font-mono font-semibold">{{ formatApiCurrency(current.price_variance_total, 2) }}</p>
        </div>
        <div v-if="current.variance_reason" class="text-xs md:col-span-4">
          <p class="text-[10px] uppercase text-text-disabled">Alasan selisih harga</p>
          <p class="mt-1">{{ current.variance_reason }}</p>
        </div>
        <div v-if="current.notes" class="text-xs md:col-span-4">
          <p class="text-[10px] uppercase text-text-disabled">Catatan</p>
          <p class="mt-1">{{ current.notes }}</p>
        </div>
        <div v-if="current.status === 'voided'" class="text-xs md:col-span-4">
          <p class="text-[10px] uppercase text-text-disabled">Alasan pembatalan</p>
          <p class="mt-1 text-error">{{ current.void_reason || '—' }}</p>
        </div>
      </section>

      <section class="overflow-x-auto rounded-2xl border border-custom-border bg-surface p-4">
        <h2 class="mb-2 text-sm font-bold">Item Invoice</h2>
        <table class="w-full min-w-[980px] text-left text-xs">
          <thead class="border-b border-custom-border text-[9px] uppercase text-text-secondary">
            <tr>
              <th class="px-3 py-2">Bahan</th>
              <th class="px-3 py-2 text-right">Qty Ditagih</th>
              <th class="px-3 py-2 text-right">Harga PO</th>
              <th class="px-3 py-2 text-right">Harga Tagih</th>
              <th class="px-3 py-2 text-right">DPP</th>
              <th class="px-3 py-2 text-right">PPN</th>
              <th class="px-3 py-2 text-right">Total</th>
              <th class="px-3 py-2 text-right">Selisih Harga</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="item in current.items ?? []" :key="item.id" class="border-t border-custom-border/50">
              <td class="px-3 py-2">
                <p class="font-bold">{{ item.raw_material?.name ?? `Bahan #${item.raw_material_id}` }}</p>
                <p class="font-mono text-[10px] text-text-secondary">{{ item.raw_material?.sku ?? '—' }}</p>
              </td>
              <td class="px-3 py-2 text-right font-mono">{{ formatApiNumber(item.billed_input_qty, 4) }}</td>
              <td class="px-3 py-2 text-right font-mono">{{ formatApiCurrency(item.po_unit_price_gross_snapshot, 2) }}</td>
              <td class="px-3 py-2 text-right font-mono">{{ formatApiCurrency(item.billed_unit_price_gross, 2) }}</td>
              <td class="px-3 py-2 text-right font-mono">{{ formatApiCurrency(item.line_net_before_tax, 2) }}</td>
              <td class="px-3 py-2 text-right font-mono">{{ formatApiCurrency(item.line_tax_amount, 2) }}</td>
              <td class="px-3 py-2 text-right font-mono">{{ formatApiCurrency(item.line_total_gross, 2) }}</td>
              <td class="px-3 py-2 text-right font-mono">{{ formatApiCurrency(item.price_variance, 2) }}</td>
            </tr>
          </tbody>
        </table>
      </section>

      <section
        v-if="canAddPayment"
        data-testid="invoice-payment-panel"
        class="space-y-3 rounded-2xl border border-custom-border bg-surface p-5"
      >
        <h2 class="text-sm font-bold">Catat Pembayaran</h2>
        <div class="grid gap-3 md:grid-cols-5">
          <label class="text-[11px] font-semibold text-text-secondary">
            Jumlah
            <input
              v-model="paymentForm.amount"
              data-testid="invoice-payment-amount"
              aria-label="Jumlah pembayaran"
              class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm font-normal"
              @input="paymentKey = null"
            />
          </label>
          <label class="text-[11px] font-semibold text-text-secondary">
            Metode
            <select
              v-model="paymentForm.payment_method"
              data-testid="invoice-payment-method"
              aria-label="Metode pembayaran"
              class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm font-normal"
              @change="paymentKey = null"
            >
              <option v-for="option in PAYMENT_METHOD_OPTIONS" :key="option.value" :value="option.value">
                {{ option.label }}
              </option>
            </select>
          </label>
          <label class="text-[11px] font-semibold text-text-secondary">
            Tanggal bayar
            <input
              v-model="paymentForm.payment_date"
              type="date"
              data-testid="invoice-payment-date"
              aria-label="Tanggal pembayaran"
              class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm font-normal"
              @input="paymentKey = null"
            />
          </label>
          <label class="text-[11px] font-semibold text-text-secondary">
            Referensi
            <input
              v-model="paymentForm.reference_number"
              data-testid="invoice-payment-ref"
              aria-label="Nomor referensi pembayaran"
              class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm font-normal"
              @input="paymentKey = null"
            />
          </label>
          <label class="text-[11px] font-semibold text-text-secondary">
            Catatan
            <input
              v-model="paymentForm.notes"
              aria-label="Catatan pembayaran"
              class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm font-normal"
              @input="paymentKey = null"
            />
          </label>
        </div>
        <button
          type="button"
          data-testid="invoice-payment-submit"
          class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-surface disabled:opacity-50"
          :disabled="isPaymentSaving"
          @click="submitPayment"
        >
          {{ isPaymentSaving ? 'Menyimpan...' : 'Simpan Pembayaran' }}
        </button>
      </section>

      <section class="rounded-2xl border border-custom-border bg-surface p-5">
        <h2 class="text-sm font-bold">Pembayaran Invoice</h2>
        <p v-if="(current.payments?.length ?? 0) === 0" class="mt-2 text-xs text-text-secondary">
          Belum ada pembayaran.
        </p>
        <div v-else class="mt-3 space-y-2">
          <div
            v-for="payment in current.payments ?? []"
            :key="payment.id"
            :data-testid="`invoice-payment-row-${payment.id}`"
            class="rounded-xl border border-custom-border/70 p-3 text-xs"
          >
            <div class="flex flex-wrap items-center justify-between gap-2">
              <div>
                <span class="font-mono font-bold">{{ formatApiCurrency(payment.amount, 2) }}</span>
                · {{ PAYMENT_METHOD_LABELS[payment.payment_method] ?? payment.payment_method }}
                · {{ formatDateID(payment.payment_date) }}
                <span
                  class="ml-1 rounded-full px-2 py-0.5 text-[10px] font-bold"
                  :class="PAYMENT_STATUS_CLASSES[payment.status]"
                >
                  {{ PAYMENT_STATUS_LABELS[payment.status] }}
                </span>
                <p v-if="payment.reference_number" class="text-[10px] text-text-secondary">
                  Ref: {{ payment.reference_number }}
                </p>
                <p v-if="payment.void_reason" class="text-[10px] text-error">
                  Alasan batal: {{ payment.void_reason }}
                </p>
              </div>
              <button
                v-if="payment.status === 'posted'"
                type="button"
                :data-testid="`invoice-payment-void-${payment.id}`"
                class="rounded-lg border border-error/30 px-2 py-1 text-[10px] font-semibold text-error"
                @click="openVoidPayment(payment.id)"
              >
                Batalkan Pembayaran
              </button>
            </div>
            <div v-if="voidingPaymentId === payment.id" class="mt-2 space-y-2 border-t border-custom-border/60 pt-2">
              <textarea
                v-model="voidPaymentReason"
                data-testid="invoice-payment-void-reason"
                aria-label="Alasan pembatalan pembayaran"
                rows="2"
                class="w-full rounded-lg border border-custom-border bg-surface px-2 py-1 text-sm"
                placeholder="Alasan pembatalan (min. 3 karakter)"
              />
              <div class="flex gap-2">
                <button
                  type="button"
                  data-testid="invoice-payment-void-confirm"
                  class="rounded-lg bg-error px-3 py-1.5 text-[11px] font-bold text-white disabled:opacity-50"
                  :disabled="isPaymentSaving"
                  @click="confirmVoidPayment"
                >
                  Konfirmasi Batal Pembayaran
                </button>
                <button
                  type="button"
                  class="rounded-lg border border-custom-border px-3 py-1.5 text-[11px] font-semibold text-text-secondary"
                  @click="voidingPaymentId = null"
                >
                  Tutup
                </button>
              </div>
            </div>
          </div>
        </div>
      </section>

      <section class="flex flex-wrap gap-2">
        <button
          v-if="canVoidInvoice"
          type="button"
          data-testid="invoice-void-open"
          class="rounded-xl border border-error/30 px-4 py-2 text-xs font-bold text-error"
          @click="showVoidInvoice = true"
        >
          Batalkan Invoice
        </button>
        <p v-if="current.status !== 'voided' && !canVoidInvoice" class="text-xs text-text-secondary">
          Invoice sudah memiliki pembayaran. Batalkan pembayaran terlebih dahulu sebelum membatalkan invoice.
        </p>
      </section>

      <section
        v-if="showVoidInvoice && canVoidInvoice"
        data-testid="invoice-void-panel"
        class="space-y-3 rounded-2xl border border-error/30 bg-error/5 p-5"
      >
        <h2 class="text-sm font-bold text-error">Batalkan Invoice</h2>
        <label class="block text-[11px] font-semibold text-text-secondary">
          Alasan pembatalan
          <textarea
            v-model="voidInvoiceReason"
            data-testid="invoice-void-reason"
            aria-label="Alasan pembatalan invoice"
            rows="2"
            class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm font-normal"
          />
        </label>
        <div class="flex gap-2">
          <button
            type="button"
            data-testid="invoice-void-confirm"
            class="rounded-xl bg-error px-4 py-2 text-xs font-bold text-white disabled:opacity-50"
            :disabled="isSaving"
            @click="confirmVoidInvoice"
          >
            Konfirmasi Batal Invoice
          </button>
          <button
            type="button"
            class="rounded-xl border border-custom-border px-4 py-2 text-xs font-semibold text-text-secondary"
            @click="showVoidInvoice = false"
          >
            Tutup
          </button>
        </div>
      </section>

      <section v-if="current.events?.length" class="rounded-2xl border border-custom-border bg-surface p-5">
        <h2 class="text-sm font-bold">Riwayat Invoice</h2>
        <ul class="mt-3 space-y-2 text-xs text-text-secondary">
          <li
            v-for="event in current.events"
            :key="event.id"
            class="flex flex-wrap justify-between gap-2 border-b border-custom-border/40 pb-2 last:border-0 last:pb-0"
          >
            <span class="font-semibold text-text-primary">{{ event.event_type }}</span>
            <span>{{ formatDateTimeID(event.created_at) }}</span>
            <span v-if="event.payload.reason" class="w-full">Alasan: {{ String(event.payload.reason) }}</span>
          </li>
        </ul>
      </section>
    </template>
  </div>
</template>
