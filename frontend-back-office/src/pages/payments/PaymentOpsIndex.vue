<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useAuthStore } from '@/shared/stores/authStore';
import { useActiveOutletStore } from '@/shared/stores/activeOutletStore';
import { usePaymentOpsStore } from '@/features/payments/stores/paymentOpsStore';
import type {
  PaymentIntentBackOffice,
  PaymentMdrRate,
  PaymentRefund,
  PaymentSettlementBatch,
} from '@shared/types/payment';

const TABS = ['intents', 'refunds', 'settlement', 'mdr'] as const;
type PaymentOpsTab = (typeof TABS)[number];

const TAB_LABELS: Record<PaymentOpsTab, string> = {
  intents: 'Antrean & Transaksi',
  refunds: 'Refund',
  settlement: 'Rekonsiliasi Settlement',
  mdr: 'Tarif MDR',
};

const MATCH_LABELS: Record<string, string> = {
  matched: 'Cocok',
  amount_mismatch: 'Selisih nominal',
  mdr_mismatch: 'Selisih MDR',
  missing_in_pos: 'Tidak ada di POS',
  missing_in_provider: 'Tidak ada di provider',
};

const MATCH_CLASSES: Record<string, string> = {
  matched: 'bg-success/10 text-success',
  amount_mismatch: 'bg-error/10 text-error',
  mdr_mismatch: 'bg-warning/10 text-warning',
  missing_in_pos: 'bg-error/10 text-error',
  missing_in_provider: 'bg-error/10 text-error',
};

const REFUND_STATUS_LABELS: Record<string, string> = {
  none: 'Tanpa refund',
  processing: 'Diproses',
  manual_refund_required: 'Refund manual',
  partially_refunded: 'Refund sebagian',
  refunded: 'Refund penuh',
};

const authStore = useAuthStore();
const outletStore = useActiveOutletStore();
const store = usePaymentOpsStore();

const activeTab = ref<PaymentOpsTab>('intents');
const activeOutletId = computed(() => outletStore.activeOutletId);
const activeOutlet = computed(() => outletStore.activeOutlet);
const isOutletInactive = computed(
  () => activeOutlet.value !== null && !activeOutlet.value.is_active,
);
const isAdmin = computed(() => authStore.user?.role === 'admin');
const canWrite = computed(() => isAdmin.value && !isOutletInactive.value);

// Intents tab filters
const intentFilters = ref({
  unsettled: false,
  unresolved: false,
  amount_mismatch: false,
  settled_after_shift_close: false,
  search: '',
});
const refundSearch = ref('');

// Detail & refund forms
const refundForm = ref({
  refund_type: 'full' as 'full' | 'partial',
  amount: '',
  reason: '',
});
const unsettledNote = ref('');
const manualForm = ref({
  refundUuid: '',
  manual_reference: '',
  manual_settled_at: '',
  manual_note: '',
});

// MDR create form
const showCreate = ref(false);
const mdrForm = ref({
  provider: 'midtrans' as 'sandbox' | 'midtrans',
  scope: 'outlet' as 'outlet' | 'global',
  min_amount: '0.00',
  max_amount: '',
  percent_rate: '0.0000',
  fixed_fee: '0.00',
  effective_from: '',
  notes: '',
});
const closingId = ref<number | null>(null);
const closeEffectiveTo = ref('');

// Settlement import form
const provider = ref<'sandbox' | 'midtrans'>('midtrans');
const settlementDate = ref(new Date().toISOString().slice(0, 10));
const selectedFile = ref<File | null>(null);
const expandedBatchId = ref<number | null>(null);

const selectedIntent = computed(() => store.selectedIntent);
const relatedRefunds = computed<PaymentRefund[]>(() => selectedIntent.value?.refunds ?? []);
const refundRows = computed(() =>
  store.intents.flatMap((intent) =>
    (intent.refunds ?? []).map((refund) => ({ intent, refund })),
  ),
);
const refundSucceededTotal = computed(() =>
  store.intents.reduce((sum, intent) => sum + Number(intent.refund_succeeded_total || 0), 0),
);
const refundOutstandingTotal = computed(() =>
  store.intents.reduce((sum, intent) => sum + Number(intent.refund_outstanding_total || 0), 0),
);

const localDateTimeInput = (date: Date): string => {
  const offset = date.getTimezoneOffset();
  return new Date(date.getTime() - offset * 60_000).toISOString().slice(0, 16);
};

const formatDateTime = (value: string | null): string => {
  if (!value) return '—';
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? value : date.toLocaleString('id-ID');
};

const formatMoney = (value: string | null): string => {
  if (value === null || value === '') return '—';
  const numeric = Number(value);
  if (!Number.isFinite(numeric)) return value;
  return new Intl.NumberFormat('id-ID', {
    style: 'currency',
    currency: 'IDR',
    maximumFractionDigits: 2,
  }).format(numeric);
};

const toIso = (localValue: string): string => new Date(localValue).toISOString();

const intentParams = (): Record<string, unknown> => {
  const params: Record<string, unknown> = { per_page: 15 };

  if (intentFilters.value.unsettled) params.unsettled = 1;
  if (intentFilters.value.unresolved) params.unresolved = 1;
  if (intentFilters.value.amount_mismatch) params.amount_mismatch = 1;
  if (intentFilters.value.settled_after_shift_close) params.settled_after_shift_close = 1;
  if (intentFilters.value.search.trim() !== '') params.search = intentFilters.value.search.trim();

  return params;
};

const loadActiveTab = async (): Promise<void> => {
  if (activeTab.value === 'intents') {
    await store.loadIntents(intentParams());
    return;
  }

  if (activeTab.value === 'refunds') {
    await store.loadIntents({
      has_refunds: 1,
      per_page: 50,
      ...(refundSearch.value.trim() !== '' ? { search: refundSearch.value.trim() } : {}),
    });
    return;
  }

  if (activeTab.value === 'settlement') {
    await store.loadSettlements();
    return;
  }

  await store.loadMdrRates();
};

const selectTab = async (tab: PaymentOpsTab): Promise<void> => {
  if (activeTab.value === tab) return;
  activeTab.value = tab;
  closingId.value = null;
  expandedBatchId.value = null;
  store.selectedIntent = null;
  await loadActiveTab();
};

const openDetail = async (intent: PaymentIntentBackOffice): Promise<void> => {
  refundForm.value = {
    refund_type:
      intent.status === 'captured_unsettled'
        ? 'full'
        : intent.refund_status === 'refunded'
          ? 'full'
          : 'partial',
    amount: intent.captured_amount ?? intent.amount,
    reason: '',
  };
  unsettledNote.value = '';
  manualForm.value = { refundUuid: '', manual_reference: '', manual_settled_at: '', manual_note: '' };
  await store.loadIntent(intent.uuid);
};

const refreshAfterIntentAction = async (): Promise<void> => {
  const uuid = store.selectedIntent?.uuid;

  if (uuid) {
    await store.loadIntent(uuid);
  }

  await loadActiveTab();
};

const submitRefund = async (): Promise<void> => {
  if (!canWrite.value || !selectedIntent.value || store.isSaving) return;

  const created = await store.createRefund(selectedIntent.value.uuid, {
    refund_type: refundForm.value.refund_type,
    amount: refundForm.value.amount,
    reason: refundForm.value.reason,
  });

  if (created) {
    refundForm.value = {
      refund_type: 'full',
      amount: '',
      reason: '',
    };
    await refreshAfterIntentAction();
  }
};

const submitRetrySettle = async (intent: PaymentIntentBackOffice): Promise<void> => {
  if (!canWrite.value || store.isSaving) return;
  const ok = await store.retrySettle(intent.uuid);
  if (ok) await refreshAfterIntentAction();
};

const submitResolveUnsettled = async (): Promise<void> => {
  if (!canWrite.value || !selectedIntent.value || store.isSaving) return;
  const ok = await store.resolveUnsettled(
    selectedIntent.value.uuid,
    unsettledNote.value.trim() === '' ? null : unsettledNote.value.trim(),
  );
  if (ok) {
    unsettledNote.value = '';
    await refreshAfterIntentAction();
  }
};

const startManualResolve = (refund: PaymentRefund): void => {
  manualForm.value = {
    refundUuid: refund.uuid,
    manual_reference: '',
    manual_settled_at: localDateTimeInput(new Date()),
    manual_note: '',
  };
};

const submitManualResolve = async (): Promise<void> => {
  if (!canWrite.value || manualForm.value.refundUuid === '' || store.isSaving) return;

  const ok = await store.resolveManualRefund(manualForm.value.refundUuid, {
    manual_reference: manualForm.value.manual_reference,
    manual_settled_at: toIso(manualForm.value.manual_settled_at),
    manual_note: manualForm.value.manual_note.trim() === '' ? null : manualForm.value.manual_note.trim(),
  });

  if (ok) {
    manualForm.value = { refundUuid: '', manual_reference: '', manual_settled_at: '', manual_note: '' };
    await refreshAfterIntentAction();
  }
};

const submitMdr = async (): Promise<void> => {
  if (!canWrite.value || store.isSaving) return;

  const ok = await store.createMdrRate({
    provider: mdrForm.value.provider,
    payment_method: 'qris',
    outlet_id: mdrForm.value.scope === 'global' ? null : undefined,
    min_amount: mdrForm.value.min_amount,
    max_amount: mdrForm.value.max_amount.trim() === '' ? null : mdrForm.value.max_amount,
    percent_rate: mdrForm.value.percent_rate,
    fixed_fee: mdrForm.value.fixed_fee,
    effective_from: toIso(mdrForm.value.effective_from),
    effective_to: null,
    notes: mdrForm.value.notes.trim() === '' ? null : mdrForm.value.notes,
  });

  if (ok) {
    showCreate.value = false;
    mdrForm.value = {
      provider: 'midtrans',
      scope: 'outlet',
      min_amount: '0.00',
      max_amount: '',
      percent_rate: '0.0000',
      fixed_fee: '0.00',
      effective_from: localDateTimeInput(new Date()),
      notes: '',
    };
    await store.loadMdrRates();
  }
};

const beginClose = (rate: PaymentMdrRate): void => {
  closingId.value = rate.id;
  closeEffectiveTo.value = localDateTimeInput(new Date());
  store.resetFeedback();
};

const submitClose = async (): Promise<void> => {
  if (!canWrite.value || closingId.value === null || store.isSaving) return;

  const ok = await store.closeMdrRate(closingId.value, toIso(closeEffectiveTo.value));

  if (ok) {
    closingId.value = null;
    await store.loadMdrRates();
  }
};

const onFileChange = (event: Event): void => {
  const input = event.target as HTMLInputElement;
  selectedFile.value = input.files?.[0] ?? null;
};

const submitSettlement = async (): Promise<void> => {
  if (!canWrite.value || !selectedFile.value || store.isSaving) return;

  const ok = await store.importSettlement({
    provider: provider.value,
    settlement_date: settlementDate.value,
    file: selectedFile.value,
  });

  if (ok) {
    selectedFile.value = null;
    await store.loadSettlements();
  }
};

const toggleBatch = (batch: PaymentSettlementBatch): void => {
  expandedBatchId.value = expandedBatchId.value === batch.id ? null : batch.id;
};

const tabLabel = (tab: PaymentOpsTab): string => TAB_LABELS[tab];

onMounted(async () => {
  mdrForm.value.effective_from = localDateTimeInput(new Date());
  await loadActiveTab();
});

watch(activeOutletId, async () => {
  closingId.value = null;
  expandedBatchId.value = null;
  showCreate.value = false;
  store.selectedIntent = null;
  await loadActiveTab();
});
</script>

<template>
  <div class="flex flex-col gap-6 pb-12">
    <header class="flex flex-wrap items-start justify-between gap-3 rounded-3xl border border-custom-border bg-surface p-6 shadow-sm">
      <div>
        <h1 class="text-2xl font-bold text-text-primary">Pembayaran Gateway</h1>
        <p class="mt-1 max-w-2xl text-sm text-text-secondary">
          Antrean transaksi QRIS dinamis, refund, tarif MDR berversi, dan rekonsiliasi CSV settlement provider.
        </p>
      </div>
      <div class="text-right text-[11px] text-text-secondary">
        <p v-if="activeOutlet" class="font-semibold text-text-primary">
          {{ activeOutlet.code }} — {{ activeOutlet.name }}
        </p>
        <p>{{ canWrite ? 'Mode admin: dapat mengubah.' : isAdmin ? 'Outlet nonaktif: baca saja.' : 'Mode baca saja.' }}</p>
      </div>
    </header>

    <nav class="flex flex-wrap gap-2 rounded-2xl border border-custom-border bg-surface p-1.5" role="tablist" aria-label="Tab pembayaran gateway">
      <button
        v-for="tab in TABS"
        :key="tab"
        type="button"
        role="tab"
        :data-tab="tab"
        :aria-selected="activeTab === tab"
        class="flex-1 rounded-xl px-3 py-3 text-xs font-semibold transition-colors"
        :class="
          activeTab === tab
            ? 'bg-primary text-white shadow-md'
            : 'text-text-secondary hover:bg-white/50 hover:text-text-primary'
        "
        @click="selectTab(tab)"
      >
        {{ tabLabel(tab) }}
      </button>
    </nav>

    <p
      v-if="store.errorMessage"
      role="alert"
      class="rounded-2xl border border-error/30 bg-error/5 p-3 text-xs font-semibold text-error"
    >
      {{ store.errorMessage }}
    </p>

      <form
        v-if="canWrite && manualForm.refundUuid !== ''"
        data-testid="resolve-manual-form"
        class="grid gap-3 rounded-2xl border border-custom-border bg-background/40 p-4 md:grid-cols-3"
        @submit.prevent="submitManualResolve"
      >
        <p class="text-[11px] font-bold md:col-span-3">Resolusi Refund Manual ({{ manualForm.refundUuid.slice(0, 12) }})</p>
        <label class="text-[11px]">
          <span class="font-semibold">Referensi manual</span>
          <input
            id="manual-refund-reference"
            v-model="manualForm.manual_reference"
            type="text"
            maxlength="128"
            class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-3 py-2"
          />
          <span v-if="store.validationErrors.manual_reference" class="mt-1 block text-error">{{ store.validationErrors.manual_reference[0] }}</span>
        </label>
        <label class="text-[11px]">
          <span class="font-semibold">Tanggal selesai manual</span>
          <input
            id="manual-refund-settled-at"
            v-model="manualForm.manual_settled_at"
            type="datetime-local"
            class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-3 py-2"
          />
          <span v-if="store.validationErrors.manual_settled_at" class="mt-1 block text-error">{{ store.validationErrors.manual_settled_at[0] }}</span>
        </label>
        <label class="text-[11px]">
          <span class="font-semibold">Catatan</span>
          <input
            id="manual-refund-note"
            v-model="manualForm.manual_note"
            type="text"
            maxlength="255"
            class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-3 py-2"
          />
        </label>
        <div class="flex gap-2 md:col-span-3">
          <button type="submit" :disabled="store.isSaving" class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-surface disabled:opacity-40">
            Simpan Resolusi Manual
          </button>
          <button
            type="button"
            class="rounded-xl border border-custom-border px-4 py-2 text-xs font-semibold"
            @click="manualForm.refundUuid = ''"
          >
            Batal
          </button>
        </div>
      </form>

    <!-- ========================================== -->
    <!-- INTENT QUEUE & TRANSACTIONS                -->
    <!-- ========================================== -->
    <section v-if="activeTab === 'intents'" class="space-y-4" data-testid="intents-panel">
      <form
        class="flex flex-wrap items-end gap-3 rounded-3xl border border-custom-border bg-surface p-5"
        @submit.prevent="loadActiveTab()"
      >
        <label class="flex items-center gap-1.5 text-[11px]">
          <input id="intent-filter-unsettled" v-model="intentFilters.unsettled" type="checkbox" />
          <span class="font-semibold">Captured unsettled</span>
        </label>
        <label class="flex items-center gap-1.5 text-[11px]">
          <input id="intent-filter-unresolved" v-model="intentFilters.unresolved" type="checkbox" />
          <span class="font-semibold">Belum di-resolve</span>
        </label>
        <label class="flex items-center gap-1.5 text-[11px]">
          <input id="intent-filter-mismatch" v-model="intentFilters.amount_mismatch" type="checkbox" />
          <span class="font-semibold">Nominal tidak sama</span>
        </label>
        <label class="flex items-center gap-1.5 text-[11px]">
          <input id="intent-filter-after-close" v-model="intentFilters.settled_after_shift_close" type="checkbox" />
          <span class="font-semibold">Settled pasca-tutup shift</span>
        </label>
        <label class="min-w-48 flex-1 text-[11px]">
          <span class="font-semibold">Cari order / merchant ID</span>
          <input
            id="intent-filter-search"
            v-model="intentFilters.search"
            type="text"
            class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-3 py-2"
            placeholder="Merchant order ID, external ID, atau UUID"
          />
        </label>
        <button type="submit" class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-surface">
          Terapkan Filter
        </button>
      </form>

      <div class="overflow-x-auto rounded-3xl border border-custom-border bg-surface">
        <table class="w-full min-w-[1050px] text-left text-[11px]">
          <thead class="border-b border-custom-border bg-background/60 text-[9px] uppercase text-text-secondary">
            <tr>
              <th class="px-4 py-2">Merchant Order</th>
              <th class="px-4 py-2">Sumber</th>
              <th class="px-4 py-2">Status</th>
              <th class="px-4 py-2 text-right">Nominal</th>
              <th class="px-4 py-2 text-right">Ditangkap</th>
              <th class="px-4 py-2">Refund</th>
              <th class="px-4 py-2">Flag</th>
              <th class="px-4 py-2 text-right">Aksi</th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="!store.isLoading && store.intents.length === 0">
              <td colspan="8" class="px-4 py-6 text-center text-text-secondary">Tidak ada transaksi pada filter ini.</td>
            </tr>
            <tr
              v-for="intent in store.intents"
              :key="intent.uuid"
              class="border-t border-custom-border/50"
              :data-testid="`intent-row-${intent.uuid}`"
            >
              <td class="px-4 py-2 font-mono text-[10px]">
                <p>{{ intent.merchant_order_id }}</p>
                <p class="text-text-secondary">{{ intent.provider }} · {{ intent.uuid.slice(0, 8) }}</p>
              </td>
              <td class="px-4 py-2">{{ intent.source_type }}</td>
              <td class="px-4 py-2">
                <span class="rounded-full bg-background px-2 py-0.5 text-[10px] font-bold uppercase">{{ intent.status }}</span>
              </td>
              <td class="px-4 py-2 text-right tabular-nums">{{ formatMoney(intent.amount) }}</td>
              <td class="px-4 py-2 text-right tabular-nums">
                {{ formatMoney(intent.captured_amount) }}
                <span
                  v-if="intent.captured_amount !== null && intent.captured_amount !== intent.amount"
                  class="ml-1 rounded-full bg-error/10 px-1.5 py-0.5 text-[9px] font-bold text-error"
                >
                  Beda nominal
                </span>
              </td>
              <td class="px-4 py-2">
                <p class="font-semibold">{{ REFUND_STATUS_LABELS[intent.refund_status] ?? intent.refund_status }}</p>
                <p class="text-[10px] text-text-secondary">
                  Sukses {{ formatMoney(intent.refund_succeeded_total) }} · Menunggu {{ formatMoney(intent.refund_outstanding_total) }}
                </p>
              </td>
              <td class="px-4 py-2">
                <span v-if="intent.settled_after_shift_close" class="mr-1 rounded-full bg-warning/10 px-2 py-0.5 text-[9px] font-bold text-warning">
                  Pasca-tutup shift
                </span>
                <span v-if="intent.status === 'captured_unsettled' && intent.unsettled_resolved_at === null" class="rounded-full bg-error/10 px-2 py-0.5 text-[9px] font-bold text-error">
                  Unsettled
                </span>
                <span v-if="intent.status === 'captured_unsettled' && intent.unsettled_resolved_at !== null" class="rounded-full bg-success/10 px-2 py-0.5 text-[9px] font-bold text-success">
                  Unsettled selesai
                </span>
              </td>
              <td class="px-4 py-2 text-right">
                <div class="flex flex-wrap justify-end gap-1">
                  <button
                    type="button"
                    class="rounded-lg border border-custom-border px-2 py-1 text-[10px] font-semibold"
                    :data-testid="`intent-detail-${intent.uuid}`"
                    @click="openDetail(intent)"
                  >
                    Detail
                  </button>
                  <button
                    v-if="canWrite && intent.status === 'captured'"
                    type="button"
                    class="rounded-lg bg-primary px-2 py-1 text-[10px] font-semibold text-surface"
                    :data-testid="`intent-retry-${intent.uuid}`"
                    @click="submitRetrySettle(intent)"
                  >
                    Retry Settle
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>

    <!-- ========================================== -->
    <!-- REFUNDS                                    -->
    <!-- ========================================== -->
    <section v-else-if="activeTab === 'refunds'" class="space-y-4" data-testid="refunds-panel">
      <div class="grid gap-4 md:grid-cols-2">
        <div class="rounded-3xl border border-custom-border bg-surface p-5">
          <p class="text-[10px] font-bold uppercase text-text-secondary">Refund sukses</p>
          <p class="mt-1 text-xl font-black tabular-nums text-success" data-testid="refund-succeeded-total">
            {{ formatMoney(refundSucceededTotal.toFixed(2)) }}
          </p>
        </div>
        <div class="rounded-3xl border border-custom-border bg-surface p-5">
          <p class="text-[10px] font-bold uppercase text-text-secondary">Refund menunggu / manual</p>
          <p class="mt-1 text-xl font-black tabular-nums text-warning" data-testid="refund-outstanding-total">
            {{ formatMoney(refundOutstandingTotal.toFixed(2)) }}
          </p>
        </div>
      </div>

      <form class="flex flex-wrap items-end gap-3" @submit.prevent="loadActiveTab()">
        <label class="min-w-56 flex-1 text-[11px]">
          <span class="font-semibold">Cari transaksi refund</span>
          <input
            id="refund-search"
            v-model="refundSearch"
            type="text"
            class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-3 py-2"
            placeholder="Merchant order ID / UUID"
          />
        </label>
        <button type="submit" class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-surface">Cari</button>
      </form>

      <div class="overflow-x-auto rounded-3xl border border-custom-border bg-surface">
        <table class="w-full min-w-[1100px] text-left text-[11px]">
          <thead class="border-b border-custom-border bg-background/60 text-[9px] uppercase text-text-secondary">
            <tr>
              <th class="px-4 py-2">Merchant Order</th>
              <th class="px-4 py-2">Refund UUID</th>
              <th class="px-4 py-2">Tipe</th>
              <th class="px-4 py-2 text-right">Nominal</th>
              <th class="px-4 py-2">Status</th>
              <th class="px-4 py-2">Resolusi</th>
              <th class="px-4 py-2 text-right">Aksi</th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="!store.isLoading && refundRows.length === 0">
              <td colspan="7" class="px-4 py-6 text-center text-text-secondary">Belum ada refund.</td>
            </tr>
            <tr
              v-for="row in refundRows"
              :key="row.refund.uuid"
              class="border-t border-custom-border/50"
              :data-testid="`refund-row-${row.refund.uuid}`"
            >
              <td class="px-4 py-2 font-mono text-[10px]">{{ row.intent.merchant_order_id }}</td>
              <td class="px-4 py-2 font-mono text-[10px]">{{ row.refund.uuid.slice(0, 12) }}</td>
              <td class="px-4 py-2 uppercase">{{ row.refund.refund_type }}</td>
              <td class="px-4 py-2 text-right tabular-nums">{{ formatMoney(row.refund.amount) }}</td>
              <td class="px-4 py-2">
                <span class="rounded-full bg-background px-2 py-0.5 text-[10px] font-bold uppercase">{{ row.refund.status }}</span>
              </td>
              <td class="px-4 py-2">
                {{ row.refund.resolution_mode ?? '—' }}
                <span v-if="row.refund.manual_reference" class="block text-[10px] text-text-secondary">
                  {{ row.refund.manual_reference }} · {{ formatDateTime(row.refund.manual_settled_at) }}
                </span>
                <span v-if="row.refund.failure_code" class="block text-[10px] text-error">{{ row.refund.failure_code }}</span>
              </td>
              <td class="px-4 py-2 text-right">
                <div class="flex flex-wrap justify-end gap-1">
                  <button
                    type="button"
                    class="rounded-lg border border-custom-border px-2 py-1 text-[10px] font-semibold"
                    @click="openDetail(row.intent)"
                  >
                    Detail
                  </button>
                  <button
                    v-if="canWrite && row.refund.status === 'manual_refund_required'"
                    type="button"
                    class="rounded-lg bg-primary px-2 py-1 text-[10px] font-semibold text-surface"
                    :data-testid="`refund-manual-${row.refund.uuid}`"
                    @click="startManualResolve(row.refund)"
                  >
                    Selesaikan Manual
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>

    <!-- ========================================== -->
    <!-- SETTLEMENT RECONCILIATION                  -->
    <!-- ========================================== -->
    <section v-else-if="activeTab === 'settlement'" class="space-y-4" data-testid="settlement-panel">
      <form
        v-if="canWrite"
        data-testid="settlement-import-form"
        class="flex flex-wrap items-end gap-3 rounded-3xl border border-custom-border bg-surface p-5"
        @submit.prevent="submitSettlement"
      >
        <label class="text-[11px]">
          <span class="font-semibold">Provider</span>
          <select id="settlement-provider" v-model="provider" class="mt-1 block rounded-lg border border-custom-border bg-surface px-3 py-2">
            <option value="midtrans">midtrans</option>
            <option value="sandbox">sandbox</option>
          </select>
        </label>
        <label class="text-[11px]">
          <span class="font-semibold">Tanggal settlement</span>
          <input id="settlement-date" v-model="settlementDate" type="date" class="mt-1 block rounded-lg border border-custom-border bg-surface px-3 py-2" />
        </label>
        <label class="text-[11px]">
          <span class="font-semibold">File CSV payout</span>
          <input id="settlement-file" type="file" accept=".csv,text/csv" class="mt-1 block text-[11px]" @change="onFileChange" />
          <span v-if="store.validationErrors.file" class="mt-1 block text-error">{{ store.validationErrors.file[0] }}</span>
        </label>
        <button type="submit" :disabled="store.isSaving || !selectedFile" class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-surface disabled:opacity-40">
          Impor CSV
        </button>
      </form>

      <div class="space-y-3">
        <div
          v-for="batch in store.settlements"
          :key="batch.id"
          class="rounded-3xl border border-custom-border bg-surface"
          :data-testid="`settlement-batch-${batch.id}`"
        >
          <button
            type="button"
            class="flex w-full flex-wrap items-center justify-between gap-3 p-4 text-left"
            @click="toggleBatch(batch)"
          >
            <div>
              <p class="text-sm font-bold text-text-primary">
                {{ batch.provider.toUpperCase() }} · {{ batch.settlement_date }}
              </p>
              <p class="text-[11px] text-text-secondary">
                {{ batch.source_filename }} · sisa {{ batch.mismatch_count }} dari {{ batch.matched_count + batch.mismatch_count }} baris
              </p>
            </div>
            <div class="flex flex-wrap items-center gap-3 text-[11px]">
              <span class="tabular-nums">Kotor {{ formatMoney(batch.provider_gross_total) }}</span>
              <span class="tabular-nums">MDR {{ formatMoney(batch.provider_mdr_total) }}</span>
              <span class="tabular-nums font-semibold">Net {{ formatMoney(batch.provider_net_total) }}</span>
              <span class="rounded-full bg-success/10 px-2 py-0.5 font-bold text-success">{{ batch.matched_count }} cocok</span>
              <span
                class="rounded-full px-2 py-0.5 font-bold"
                :class="batch.mismatch_count > 0 ? 'bg-error/10 text-error' : 'bg-background text-text-secondary'"
              >
                {{ batch.mismatch_count }} selisih
              </span>
            </div>
          </button>

          <div v-if="expandedBatchId === batch.id" class="overflow-x-auto border-t border-custom-border">
            <table class="w-full min-w-[760px] text-left text-[11px]">
              <thead class="bg-background/60 text-[9px] uppercase text-text-secondary">
                <tr>
                  <th class="px-4 py-2">Merchant Order</th>
                  <th class="px-4 py-2">External ID</th>
                  <th class="px-4 py-2 text-right">Kotor</th>
                  <th class="px-4 py-2 text-right">MDR</th>
                  <th class="px-4 py-2 text-right">Net</th>
                  <th class="px-4 py-2">Status Match</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="line in batch.lines ?? []" :key="line.id" class="border-t border-custom-border/50">
                  <td class="px-4 py-2 font-mono text-[10px]">{{ line.merchant_order_id }}</td>
                  <td class="px-4 py-2 font-mono text-[10px]">{{ line.external_payment_id ?? '—' }}</td>
                  <td class="px-4 py-2 text-right tabular-nums">{{ formatMoney(line.provider_gross_amount) }}</td>
                  <td class="px-4 py-2 text-right tabular-nums">{{ formatMoney(line.provider_mdr_amount) }}</td>
                  <td class="px-4 py-2 text-right tabular-nums">{{ formatMoney(line.provider_net_amount) }}</td>
                  <td class="px-4 py-2">
                    <span class="rounded-full px-2 py-0.5 text-[10px] font-bold" :class="MATCH_CLASSES[line.match_status] ?? 'bg-background'">
                      {{ MATCH_LABELS[line.match_status] ?? line.match_status }}
                    </span>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>

        <p v-if="!store.isLoading && store.settlements.length === 0" class="rounded-3xl border border-custom-border bg-surface p-6 text-center text-xs text-text-secondary">
          Belum ada batch CSV settlement yang diimpor.
        </p>
      </div>
    </section>

    <!-- ========================================== -->
    <!-- MDR RATES                                  -->
    <!-- ========================================== -->
    <section v-else class="space-y-4" data-testid="mdr-rates-panel">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <p class="text-xs text-text-secondary">
          Interval waktu bersifat half-open [effective_from, effective_to); tier nominal inklusif.
        </p>
        <button
          v-if="canWrite"
          type="button"
          data-testid="mdr-create-toggle"
          class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-surface"
          @click="showCreate = !showCreate"
        >
          {{ showCreate ? 'Tutup Form' : '+ Tarif MDR' }}
        </button>
      </div>

      <form
        v-if="showCreate && canWrite"
        data-testid="mdr-create-form"
        class="grid gap-4 rounded-3xl border border-custom-border bg-surface p-5 md:grid-cols-3"
        @submit.prevent="submitMdr"
      >
        <label class="text-[11px]">
          <span class="font-semibold">Provider</span>
          <select id="mdr-provider" v-model="mdrForm.provider" class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-3 py-2">
            <option value="midtrans">midtrans</option>
            <option value="sandbox">sandbox</option>
          </select>
          <span v-if="store.validationErrors.provider" class="mt-1 block text-error">{{ store.validationErrors.provider[0] }}</span>
        </label>

        <label class="text-[11px]">
          <span class="font-semibold">Cakupan</span>
          <select id="mdr-scope" v-model="mdrForm.scope" class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-3 py-2">
            <option value="outlet">Outlet aktif</option>
            <option value="global">Global (fallback semua outlet)</option>
          </select>
          <span v-if="store.validationErrors.outlet_id" class="mt-1 block text-error">{{ store.validationErrors.outlet_id[0] }}</span>
        </label>

        <label class="text-[11px]">
          <span class="font-semibold">Berlaku mulai</span>
          <input id="mdr-effective-from" v-model="mdrForm.effective_from" type="datetime-local" class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-3 py-2" />
          <span v-if="store.validationErrors.effective_from" class="mt-1 block text-error">{{ store.validationErrors.effective_from[0] }}</span>
        </label>

        <label class="text-[11px]">
          <span class="font-semibold">Tier min (Rp)</span>
          <input id="mdr-min-amount" v-model="mdrForm.min_amount" type="text" inputmode="decimal" class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-3 py-2" />
          <span v-if="store.validationErrors.min_amount" class="mt-1 block text-error">{{ store.validationErrors.min_amount[0] }}</span>
        </label>

        <label class="text-[11px]">
          <span class="font-semibold">Tier maks (kosong = tanpa batas)</span>
          <input id="mdr-max-amount" v-model="mdrForm.max_amount" type="text" inputmode="decimal" class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-3 py-2" />
          <span v-if="store.validationErrors.max_amount" class="mt-1 block text-error">{{ store.validationErrors.max_amount[0] }}</span>
        </label>

        <label class="text-[11px]">
          <span class="font-semibold">Persen MDR (%)</span>
          <input id="mdr-percent-rate" v-model="mdrForm.percent_rate" type="text" inputmode="decimal" class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-3 py-2" />
          <span v-if="store.validationErrors.percent_rate" class="mt-1 block text-error">{{ store.validationErrors.percent_rate[0] }}</span>
        </label>

        <label class="text-[11px]">
          <span class="font-semibold">Biaya tetap (Rp)</span>
          <input id="mdr-fixed-fee" v-model="mdrForm.fixed_fee" type="text" inputmode="decimal" class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-3 py-2" />
          <span v-if="store.validationErrors.fixed_fee" class="mt-1 block text-error">{{ store.validationErrors.fixed_fee[0] }}</span>
        </label>

        <label class="text-[11px] md:col-span-2">
          <span class="font-semibold">Catatan</span>
          <input id="mdr-notes" v-model="mdrForm.notes" type="text" maxlength="255" class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-3 py-2" />
          <span v-if="store.validationErrors.notes" class="mt-1 block text-error">{{ store.validationErrors.notes[0] }}</span>
        </label>

        <div class="md:col-span-3">
          <button type="submit" :disabled="store.isSaving" class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-surface disabled:opacity-40">
            Simpan Tarif MDR
          </button>
        </div>
      </form>

      <div class="overflow-x-auto rounded-3xl border border-custom-border bg-surface">
        <table class="w-full min-w-[900px] text-left text-[11px]">
          <thead class="border-b border-custom-border bg-background/60 text-[9px] uppercase text-text-secondary">
            <tr>
              <th class="px-4 py-2">Provider</th>
              <th class="px-4 py-2">Cakupan</th>
              <th class="px-4 py-2 text-right">Tier Nominal</th>
              <th class="px-4 py-2 text-right">Persen</th>
              <th class="px-4 py-2 text-right">Biaya Tetap</th>
              <th class="px-4 py-2">Berlaku</th>
              <th class="px-4 py-2">Status</th>
              <th class="px-4 py-2 text-right">Aksi</th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="!store.isLoading && store.mdrRates.length === 0">
              <td colspan="8" class="px-4 py-6 text-center text-text-secondary">Belum ada tarif MDR.</td>
            </tr>
            <tr v-for="rate in store.mdrRates" :key="rate.id" class="border-t border-custom-border/50" :data-testid="`mdr-row-${rate.id}`">
              <td class="px-4 py-2 font-semibold uppercase">{{ rate.provider }}</td>
              <td class="px-4 py-2">{{ rate.outlet_id === null ? 'Global' : `Outlet #${rate.outlet_id}` }}</td>
              <td class="px-4 py-2 text-right tabular-nums">
                {{ formatMoney(rate.min_amount) }} – {{ rate.max_amount === null ? '∞' : formatMoney(rate.max_amount) }}
              </td>
              <td class="px-4 py-2 text-right tabular-nums">{{ rate.percent_rate }}%</td>
              <td class="px-4 py-2 text-right tabular-nums">{{ formatMoney(rate.fixed_fee) }}</td>
              <td class="px-4 py-2">
                {{ formatDateTime(rate.effective_from) }} →
                {{ rate.effective_to ? formatDateTime(rate.effective_to) : 'sekarang' }}
              </td>
              <td class="px-4 py-2">
                <span
                  class="rounded-full px-2 py-0.5 text-[10px] font-bold"
                  :class="rate.effective_to === null ? 'bg-success/10 text-success' : 'bg-background text-text-secondary'"
                >
                  {{ rate.effective_to === null ? 'Aktif' : 'Ditutup' }}
                </span>
              </td>
              <td class="px-4 py-2 text-right">
                <template v-if="canWrite && rate.effective_to === null">
                  <button
                    v-if="closingId !== rate.id"
                    type="button"
                    class="rounded-lg border border-custom-border px-2 py-1 text-[10px] font-semibold"
                    :data-testid="`mdr-close-start-${rate.id}`"
                    @click="beginClose(rate)"
                  >
                    Tutup
                  </button>
                </template>
                <span v-else class="text-text-secondary">—</span>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <form
        v-if="closingId !== null && canWrite"
        data-testid="mdr-close-form"
        class="flex flex-wrap items-end gap-3 rounded-2xl border border-custom-border bg-surface p-4"
        @submit.prevent="submitClose"
      >
        <label class="text-[11px]">
          <span class="font-semibold">Tutup tarif #{{ closingId }} efektif sebelum</span>
          <input id="mdr-close-effective-to" v-model="closeEffectiveTo" type="datetime-local" class="mt-1 block rounded-lg border border-custom-border bg-surface px-3 py-2" />
          <span v-if="store.validationErrors.effective_to" class="mt-1 block text-error">{{ store.validationErrors.effective_to[0] }}</span>
        </label>
        <button type="submit" :disabled="store.isSaving" class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-surface disabled:opacity-40">
          Simpan Penutupan
        </button>
        <button type="button" class="rounded-xl border border-custom-border px-4 py-2 text-xs font-semibold" @click="closingId = null">
          Batal
        </button>
      </form>
    </section>

    <!-- ========================================== -->
    <!-- SELECTED INTENT DETAIL & ACTIONS            -->
    <!-- ========================================== -->
    <section
      v-if="selectedIntent"
      data-testid="intent-detail-panel"
      class="space-y-4 rounded-3xl border border-primary/30 bg-surface p-5"
    >
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h2 class="text-sm font-bold">Detail Transaksi</h2>
          <p class="font-mono text-[10px] text-text-secondary">{{ selectedIntent.uuid }} · {{ selectedIntent.merchant_order_id }}</p>
        </div>
        <button type="button" class="rounded-lg border border-custom-border px-3 py-1 text-[10px] font-semibold" @click="store.selectedIntent = null">
          Tutup Detail
        </button>
      </div>

      <dl class="grid gap-2 text-[11px] md:grid-cols-3">
        <div><dt class="text-text-secondary">Status</dt><dd class="font-semibold uppercase">{{ selectedIntent.status }}</dd></div>
        <div><dt class="text-text-secondary">Sumber</dt><dd>{{ selectedIntent.source_type }}</dd></div>
        <div><dt class="text-text-secondary">Provider / metode</dt><dd>{{ selectedIntent.provider }} · {{ selectedIntent.payment_method }}</dd></div>
        <div><dt class="text-text-secondary">Nominal tagihan</dt><dd class="tabular-nums">{{ formatMoney(selectedIntent.amount) }}</dd></div>
        <div><dt class="text-text-secondary">Nominal ditangkap</dt><dd class="tabular-nums">{{ formatMoney(selectedIntent.captured_amount) }}</dd></div>
        <div><dt class="text-text-secondary">Refund</dt><dd>{{ REFUND_STATUS_LABELS[selectedIntent.refund_status] ?? selectedIntent.refund_status }}</dd></div>
        <div><dt class="text-text-secondary">Refund sukses</dt><dd class="tabular-nums">{{ formatMoney(selectedIntent.refund_succeeded_total) }}</dd></div>
        <div><dt class="text-text-secondary">Refund menunggu</dt><dd class="tabular-nums">{{ formatMoney(selectedIntent.refund_outstanding_total) }}</dd></div>
        <div><dt class="text-text-secondary">MDR estimasi / aktual</dt><dd class="tabular-nums">{{ formatMoney(selectedIntent.estimated_mdr_amount) }} / {{ formatMoney(selectedIntent.actual_mdr_amount) }}</dd></div>
        <div><dt class="text-text-secondary">External payment ID</dt><dd class="font-mono text-[10px]">{{ selectedIntent.external_payment_id ?? '—' }}</dd></div>
        <div><dt class="text-text-secondary">Order settled</dt><dd>{{ selectedIntent.settled_order_id ?? '—' }}</dd></div>
        <div><dt class="text-text-secondary">Ditangkap / settle</dt><dd>{{ formatDateTime(selectedIntent.captured_at) }} / {{ formatDateTime(selectedIntent.settled_at) }}</dd></div>
        <div v-if="selectedIntent.unsettled_reason"><dt class="text-text-secondary">Alasan unsettled</dt><dd>{{ selectedIntent.unsettled_reason }}</dd></div>
        <div v-if="selectedIntent.unsettled_resolution_note"><dt class="text-text-secondary">Catatan resolusi</dt><dd>{{ selectedIntent.unsettled_resolution_note }}</dd></div>
        <div v-if="selectedIntent.settled_after_shift_close"><dt class="text-text-secondary">Pasca-tutup shift</dt><dd>Ya (dikecualikan dari Z-Report)</dd></div>
      </dl>

      <div v-if="canWrite && selectedIntent.status === 'captured'" class="flex gap-2">
        <button
          type="button"
          data-testid="detail-retry-settle"
          :disabled="store.isSaving"
          class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-surface disabled:opacity-40"
          @click="submitRetrySettle(selectedIntent)"
        >
          Retry Settle
        </button>
      </div>

      <form
        v-if="canWrite && selectedIntent.status === 'captured_unsettled' && selectedIntent.unsettled_resolved_at === null"
        data-testid="resolve-unsettled-form"
        class="space-y-2 rounded-2xl border border-custom-border bg-background/40 p-4"
        @submit.prevent="submitResolveUnsettled"
      >
        <p class="text-[11px] font-bold">Selesaikan Antrean Captured Unsettled (admin)</p>
        <p class="text-[10px] text-text-secondary">
          Wajib catatan bila saldo belum direfund penuh; catatan eksplisit untuk rekonsiliasi manual.
        </p>
        <label class="block text-[11px]">
          <span class="font-semibold">Catatan resolusi</span>
          <textarea
            id="resolve-unsettled-note"
            v-model="unsettledNote"
            rows="2"
            class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-3 py-2"
          ></textarea>
        </label>
        <button type="submit" :disabled="store.isSaving" class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-surface disabled:opacity-40">
          Selesaikan Unsettled
        </button>
      </form>

      <form
        v-if="canWrite && (selectedIntent.status === 'settled' || selectedIntent.status === 'captured_unsettled')"
        data-testid="refund-request-form"
        class="grid gap-3 rounded-2xl border border-custom-border bg-background/40 p-4 md:grid-cols-4"
        @submit.prevent="submitRefund"
      >
        <p class="text-[11px] font-bold md:col-span-4">Ajukan Refund</p>
        <label class="text-[11px]">
          <span class="font-semibold">Tipe refund</span>
          <select
            id="refund-type"
            v-model="refundForm.refund_type"
            :disabled="selectedIntent.status === 'captured_unsettled'"
            class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-3 py-2 disabled:opacity-60"
          >
            <option value="full">Penuh</option>
            <option value="partial" :disabled="selectedIntent.status === 'captured_unsettled'">Sebagian</option>
          </select>
        </label>
        <label class="text-[11px]">
          <span class="font-semibold">Nominal (Rp)</span>
          <input
            id="refund-amount"
            v-model="refundForm.amount"
            type="text"
            inputmode="decimal"
            class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-3 py-2"
          />
          <span v-if="store.validationErrors.amount" class="mt-1 block text-error">{{ store.validationErrors.amount[0] }}</span>
        </label>
        <label class="text-[11px] md:col-span-2">
          <span class="font-semibold">Alasan</span>
          <input
            id="refund-reason"
            v-model="refundForm.reason"
            type="text"
            maxlength="255"
            class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-3 py-2"
          />
          <span v-if="store.validationErrors.reason" class="mt-1 block text-error">{{ store.validationErrors.reason[0] }}</span>
        </label>
        <div class="md:col-span-4">
          <button type="submit" :disabled="store.isSaving" class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-surface disabled:opacity-40">
            Ajukan Refund
          </button>
        </div>
      </form>

      <div v-if="relatedRefunds.length > 0" class="space-y-2">
        <h3 class="text-[11px] font-bold uppercase text-text-secondary">Riwayat Refund</h3>
        <div
          v-for="refund in relatedRefunds"
          :key="refund.uuid"
          class="rounded-2xl border border-custom-border bg-background/30 p-3 text-[11px]"
        >
          <div class="flex flex-wrap items-center justify-between gap-2">
            <p class="font-semibold">
              {{ refund.refund_type.toUpperCase() }} · {{ formatMoney(refund.amount) }} · {{ refund.status }}
            </p>
            <button
              v-if="canWrite && refund.status === 'manual_refund_required'"
              type="button"
              class="rounded-lg bg-primary px-2 py-1 text-[10px] font-semibold text-surface"
              :data-testid="`detail-manual-${refund.uuid}`"
              @click="startManualResolve(refund)"
            >
              Selesaikan Manual
            </button>
          </div>
          <p class="text-[10px] text-text-secondary">
            {{ refund.reason }} · key {{ refund.refund_key }} · mode {{ refund.resolution_mode ?? '—' }}
            <template v-if="refund.failure_code"> · {{ refund.failure_code }}</template>
          </p>
        </div>
      </div>

    </section>
  </div>
</template>
