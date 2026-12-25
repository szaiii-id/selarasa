<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useAuthStore } from '@/shared/stores/authStore';
import { useActiveOutletStore } from '@/shared/stores/activeOutletStore';
import { usePaymentOpsStore } from '@/features/payments/stores/paymentOpsStore';
import type { PaymentMdrRate, PaymentSettlementBatch } from '@shared/types/payment';

const TABS = ['mdr', 'settlement'] as const;
type PaymentOpsTab = (typeof TABS)[number];

const TAB_LABELS: Record<PaymentOpsTab, string> = {
  mdr: 'Tarif MDR',
  settlement: 'Rekonsiliasi Settlement',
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

const authStore = useAuthStore();
const outletStore = useActiveOutletStore();
const store = usePaymentOpsStore();

const activeTab = ref<PaymentOpsTab>('mdr');
const activeOutletId = computed(() => outletStore.activeOutletId);
const activeOutlet = computed(() => outletStore.activeOutlet);
const isOutletInactive = computed(
  () => activeOutlet.value !== null && !activeOutlet.value.is_active,
);
const isAdmin = computed(() => authStore.user?.role === 'admin');
const canWrite = computed(() => isAdmin.value && !isOutletInactive.value);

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

const loadActiveTab = async (): Promise<void> => {
  if (activeTab.value === 'mdr') {
    await store.loadMdrRates();
  } else {
    await store.loadSettlements();
  }
};

const selectTab = async (tab: PaymentOpsTab): Promise<void> => {
  if (activeTab.value === tab) return;
  activeTab.value = tab;
  closingId.value = null;
  expandedBatchId.value = null;
  await loadActiveTab();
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
      effective_from: '',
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
  await loadActiveTab();
});
</script>

<template>
  <div class="flex flex-col gap-6 pb-12">
    <header class="flex flex-wrap items-start justify-between gap-3 rounded-3xl border border-custom-border bg-surface p-6 shadow-sm">
      <div>
        <h1 class="text-2xl font-bold text-text-primary">Pembayaran Gateway</h1>
        <p class="mt-1 max-w-2xl text-sm text-text-secondary">
          Tarif MDR berversi dan rekonsiliasi CSV settlement provider QRIS dinamis.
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
        class="flex-1 rounded-xl px-4 py-3 text-sm font-semibold transition-colors"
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

    <!-- MDR RATES -->
    <section v-if="activeTab === 'mdr'" class="space-y-4" data-testid="mdr-rates-panel">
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

    <!-- SETTLEMENT RECONCILIATION -->
    <section v-else class="space-y-4" data-testid="settlement-panel">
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
  </div>
</template>
