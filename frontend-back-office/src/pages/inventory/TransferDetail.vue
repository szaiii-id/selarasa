<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { storeToRefs } from 'pinia';
import { useAuthStore } from '@/shared/stores/authStore';
import { useActiveOutletStore } from '@/shared/stores/activeOutletStore';
import { useStockTransferStore } from '@/features/inventory/transfers/stores/stockTransferStore';
import { newIdempotencyKey } from '@shared/utils/idempotencyKey';
import { formatApiNumber } from '@/features/inventory/shared/utils/inventoryNumber';
import { formatReportMoney } from '@/features/reports/utils/format';
import {
  DISCREPANCY_REASON_LABELS,
  DISCREPANCY_RESOLUTION_LABELS,
  TRANSFER_EVENT_LABELS,
  TRANSFER_STATUS_CLASSES,
  TRANSFER_STATUS_LABELS,
  ageBadgeLabel,
  computeShortagePreview,
} from '@/features/inventory/transfers/utils/transferDisplay';
import type {
  DiscrepancyReason,
  DiscrepancyResolution,
  StockTransferItem,
} from '@/features/inventory/transfers/types/transfer';

interface ReceiveRowState {
  received_qty: string | number;
  discrepancy_reason: DiscrepancyReason | '';
}

const route = useRoute();
const router = useRouter();
const authStore = useAuthStore();
const outletStore = useActiveOutletStore();
const store = useStockTransferStore();
const { current, isLoading, isSaving, errorMessage, validationErrors } = storeToRefs(store);
const { activeOutletId } = storeToRefs(outletStore);

const transferId = computed(() => Number(route.params.id));
const role = computed(() => authStore.user?.role ?? null);
const canViewCosts = computed(() => role.value === 'admin' || role.value === 'manager');
const isInventoryRole = computed(() => role.value === 'inventory');
const validationText = computed(() =>
  Object.values(validationErrors.value).flat().join(' '),
);

const localError = ref<string | null>(null);
const cancelReason = ref('');
const discrepancyNotes = ref('');
const discrepancyResolution = ref<DiscrepancyResolution | ''>('');
const receiveState = reactive<Record<number, ReceiveRowState>>({});

const items = computed<StockTransferItem[]>(() => current.value?.items ?? []);
const sourceOutlet = computed(() => current.value?.source_outlet ?? null);
const destinationOutlet = computed(() => current.value?.destination_outlet ?? null);
const isSourceActive = computed(
  () => current.value !== null && activeOutletId.value === current.value.source_outlet_id,
);
const isDestinationActive = computed(
  () => current.value !== null && activeOutletId.value === current.value.destination_outlet_id,
);

const isDraft = computed(() => current.value?.status === 'draft');
const isInTransit = computed(() => current.value?.status === 'in_transit');
const isTerminal = computed(
  () => current.value?.status === 'received' || current.value?.status === 'cancelled',
);

const mismatch = computed<{
  message: string;
  targetId: number;
  targetCode: string;
  targetAccessible: boolean;
} | null>(() => {
  if (!current.value) return null;

  if (isDraft.value && isDestinationActive.value && !isSourceActive.value) {
    const target = sourceOutlet.value;
    return {
      message: 'Draft transfer harus dikirim dari outlet sumber. Pindah ke outlet sumber untuk melanjutkan.',
      targetId: current.value.source_outlet_id,
      targetCode: target?.code ?? `#${current.value.source_outlet_id}`,
      targetAccessible: outletStore.outlets.some((outlet) => outlet.id === current.value?.source_outlet_id),
    };
  }

  if (isInTransit.value && isSourceActive.value && !isDestinationActive.value) {
    const target = destinationOutlet.value;
    return {
      message: 'Transfer sedang dalam perjalanan. Penerimaan dilakukan di outlet tujuan.',
      targetId: current.value.destination_outlet_id,
      targetCode: target?.code ?? `#${current.value.destination_outlet_id}`,
      targetAccessible: outletStore.outlets.some((outlet) => outlet.id === current.value?.destination_outlet_id),
    };
  }

  return null;
});

const canCancel = computed(() => {
  if (!current.value) return false;
  if (isDraft.value) return isSourceActive.value;
  if (isInTransit.value) {
    return (role.value === 'admin' || role.value === 'manager')
      && (isSourceActive.value || isDestinationActive.value);
  }
  return false;
});

const totalLineValue = computed(() => {
  let total = 0;
  for (const item of items.value) {
    const value = Number(item.line_value ?? 0);
    if (Number.isFinite(value)) total += value;
  }
  return total.toFixed(2);
});

const reasons: DiscrepancyReason[] = [
  'damaged_in_transit',
  'spoilage',
  'short_shipped',
  'lost',
  'other',
];
const resolutions: DiscrepancyResolution[] = ['transit_loss', 'return_to_source'];

const syncReceiveForm = (): void => {
  const list = current.value?.items ?? [];
  for (const item of list) {
    if (!receiveState[item.id]) {
      receiveState[item.id] = {
        received_qty: item.received_qty ?? item.sent_qty ?? '',
        discrepancy_reason: item.discrepancy_reason ?? '',
      };
    }
  }
  discrepancyResolution.value = current.value?.discrepancy_resolution ?? '';
  discrepancyNotes.value = current.value?.discrepancy_notes ?? '';
};

const load = async (): Promise<void> => {
  if (!Number.isFinite(transferId.value) || transferId.value <= 0) return;
  localError.value = null;
  const ok = await store.fetchDetail(transferId.value);
  if (ok) syncReceiveForm();
};

const quickSwitchOutlet = (): void => {
  if (!mismatch.value || !mismatch.value.targetAccessible) return;
  outletStore.setActiveOutlet(mismatch.value.targetId);
};

const ensureReceiveState = (item: StockTransferItem): ReceiveRowState => {
  if (!receiveState[item.id]) {
    receiveState[item.id] = {
      received_qty: item.received_qty ?? item.sent_qty ?? '',
      discrepancy_reason: item.discrepancy_reason ?? '',
    };
  }
  return receiveState[item.id]!;
};

const shortageFor = (item: StockTransferItem): string => {
  const row = ensureReceiveState(item);
  return computeShortagePreview(item.sent_qty, row.received_qty);
};

const hasShortage = computed(() =>
  items.value.some((item) => Number(shortageFor(item)) > 0),
);

const dispatchTransfer = async (): Promise<void> => {
  if (!current.value) return;
  localError.value = null;
  await store.dispatch(current.value.id, current.value.version, newIdempotencyKey());
};

const submitReceive = async (): Promise<void> => {
  if (!current.value) return;
  localError.value = null;

  const payloadItems = [];
  let anyShortage = false;

  for (const item of items.value) {
    const row = ensureReceiveState(item);
    const received = String(row.received_qty).trim();

    if (received === '' || Number.isNaN(Number(received))) {
      localError.value = 'Isi jumlah diterima untuk semua bahan.';
      return;
    }

    if (Number(received) < 0 || Number(received) > Number(item.sent_qty)) {
      localError.value = 'Jumlah diterima harus antara 0 dan jumlah kirim.';
      return;
    }

    const shortage = Number(computeShortagePreview(item.sent_qty, received));
    if (shortage > 0) {
      anyShortage = true;
      if (!row.discrepancy_reason) {
        localError.value = 'Pilih alasan selisih untuk bahan yang kurang diterima.';
        return;
      }
    }

    payloadItems.push({
      raw_material_id: item.raw_material_id,
      received_qty: received,
      ...(shortage > 0 ? { discrepancy_reason: row.discrepancy_reason as DiscrepancyReason } : {}),
    });
  }

  if (anyShortage && discrepancyResolution.value === '') {
    localError.value = 'Pilih penyelesaian selisih (transit loss atau return to source).';
    return;
  }

  const updated = await store.receive(
    current.value.id,
    {
      version: current.value.version,
      items: payloadItems,
      ...(anyShortage
        ? {
            discrepancy_resolution: discrepancyResolution.value as DiscrepancyResolution,
            discrepancy_notes: discrepancyNotes.value.trim() || null,
          }
        : {}),
    },
    newIdempotencyKey(),
  );

  if (updated) syncReceiveForm();
};

const submitCancel = async (): Promise<void> => {
  if (!current.value) return;
  localError.value = null;
  const reason = cancelReason.value.trim();
  if (reason.length < 3) {
    localError.value = 'Alasan pembatalan minimal 3 karakter.';
    return;
  }
  const updated = await store.cancel(current.value.id, current.value.version, reason);
  if (updated) cancelReason.value = '';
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

const formatQty = (value: string | null | undefined, unit?: string | null): string => {
  if (value === null || value === undefined) return '—';
  const formatted = formatApiNumber(value, 4);
  return unit ? `${formatted} ${unit}` : formatted;
};

const formatRp = (value: string | null | undefined): string =>
  value === null || value === undefined ? 'Belum bernilai' : formatReportMoney(value);

const goBack = (): void => {
  void router.push({ name: 'InventoryTransfers' });
};

watch([transferId, activeOutletId], () => {
  void load();
});

onMounted(() => {
  void load();
});
</script>

<template>
  <div class="flex flex-col gap-5 pb-12">
    <button type="button" class="self-start text-xs font-semibold text-text-secondary" @click="goBack">
      ← Kembali ke Transfer Stok
    </button>

    <p v-if="isLoading" class="py-8 text-center text-xs text-text-secondary">Memuat transfer stok...</p>

    <p
      v-else-if="!current && errorMessage"
      role="alert"
      class="rounded-2xl border border-error/30 bg-error/5 p-4 text-xs font-semibold text-error"
    >
      {{ errorMessage }}
    </p>

    <template v-else-if="current">
      <header class="flex flex-wrap items-start justify-between gap-4 rounded-3xl border border-custom-border bg-surface p-6 shadow-sm">
        <div>
          <h1 class="text-xl font-bold text-text-primary">{{ current.transfer_number }}</h1>
          <p class="mt-1 text-xs text-text-secondary">
            {{ sourceOutlet?.code ?? current.source_outlet_id }} — {{ sourceOutlet?.name ?? '' }}
            →
            {{ destinationOutlet?.code ?? current.destination_outlet_id }} — {{ destinationOutlet?.name ?? '' }}
          </p>
          <p v-if="isInventoryRole" class="mt-1 text-[11px] text-text-secondary">
            Mode staf inventory: jumlah bahan saja, nilai rupiah disembunyikan.
          </p>
        </div>
        <div class="text-right">
          <span
            data-testid="transfer-status"
            class="rounded-full px-3 py-1 text-xs font-bold"
            :class="TRANSFER_STATUS_CLASSES[current.status]"
          >
            {{ TRANSFER_STATUS_LABELS[current.status] }}
          </span>
          <p
            v-if="current.status === 'in_transit' && ageBadgeLabel(current.is_critical_48h, current.is_overdue_24h)"
            class="mt-2 text-[11px] font-bold"
            :class="current.is_critical_48h ? 'text-error' : 'text-warning'"
            data-testid="transfer-detail-age"
          >
            Dalam perjalanan {{ ageBadgeLabel(current.is_critical_48h, current.is_overdue_24h) }}
          </p>
        </div>
      </header>

      <div
        v-if="errorMessage || localError || validationText"
        role="alert"
        class="rounded-2xl border border-error/30 bg-error/5 p-4 text-xs font-semibold text-error"
      >
        {{ localError || errorMessage }}
        <span v-if="validationText" class="mt-1 block font-normal">{{ validationText }}</span>
      </div>

      <section
        v-if="mismatch"
        data-testid="transfer-outlet-mismatch"
        role="status"
        class="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-warning/30 bg-warning/10 p-4 text-xs font-semibold text-warning"
      >
        <span>{{ mismatch.message }}</span>
        <button
          v-if="mismatch.targetAccessible"
          type="button"
          data-testid="transfer-switch-outlet"
          class="rounded-xl bg-primary px-3 py-1.5 text-[11px] font-bold text-surface"
          @click="quickSwitchOutlet"
        >
          Pindah ke {{ mismatch.targetCode }}
        </button>
        <span v-else class="font-normal">Outlet {{ mismatch.targetCode }} tidak dapat diakses dari akun ini.</span>
      </section>

      <section class="grid gap-3 md:grid-cols-4">
        <div class="rounded-2xl border border-white/60 bg-white/40 p-4">
          <p class="text-[10px] font-bold uppercase text-text-secondary">Dibuat</p>
          <p class="mt-1 text-xs font-semibold">{{ formatDate(current.created_at) }}</p>
        </div>
        <div class="rounded-2xl border border-white/60 bg-white/40 p-4">
          <p class="text-[10px] font-bold uppercase text-text-secondary">Dikirim</p>
          <p class="mt-1 text-xs font-semibold">{{ formatDate(current.dispatched_at) }}</p>
        </div>
        <div class="rounded-2xl border border-white/60 bg-white/40 p-4">
          <p class="text-[10px] font-bold uppercase text-text-secondary">Diterima</p>
          <p class="mt-1 text-xs font-semibold">{{ formatDate(current.received_at) }}</p>
        </div>
        <div v-if="canViewCosts" class="rounded-2xl border border-white/60 bg-white/40 p-4">
          <p class="text-[10px] font-bold uppercase text-text-secondary">Nilai Baris</p>
          <p class="mt-1 text-xs font-semibold tabular-nums" data-testid="transfer-total-value">
            {{ formatReportMoney(totalLineValue) }}
          </p>
        </div>
        <div v-else class="rounded-2xl border border-white/60 bg-white/40 p-4">
          <p class="text-[10px] font-bold uppercase text-text-secondary">Jumlah Item</p>
          <p class="mt-1 text-xs font-semibold">{{ items.length }} bahan</p>
        </div>
      </section>

      <section
        v-if="current.status === 'draft' && isSourceActive"
        class="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-custom-border bg-surface p-4"
      >
        <div>
          <h2 class="text-sm font-bold">Kirim Transfer</h2>
          <p class="text-[11px] text-text-secondary">
            Stok outlet sumber akan dipindahkan menjadi in-transit.
          </p>
        </div>
        <button
          type="button"
          data-testid="transfer-dispatch"
          class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-surface disabled:opacity-50"
          :disabled="isSaving"
          @click="dispatchTransfer"
        >
          {{ isSaving ? 'Memproses...' : 'Kirim Transfer' }}
        </button>
      </section>

      <section class="overflow-x-auto rounded-2xl border border-white/60 bg-white/40">
        <table class="w-full min-w-[760px] text-left text-xs">
          <thead class="border-b border-custom-border bg-background/60 text-[9px] uppercase text-text-secondary">
            <tr>
              <th class="px-4 py-2">Bahan</th>
              <th class="px-4 py-2 text-right">Dikirim</th>
              <th class="px-4 py-2 text-right">Diterima</th>
              <th class="px-4 py-2 text-right">Kurang</th>
              <th class="px-4 py-2">Alasan Selisih</th>
              <th v-if="canViewCosts" class="px-4 py-2 text-right">Nilai Baris</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="item in items" :key="item.id" class="border-t border-custom-border/50">
              <td class="px-4 py-2.5">
                <p class="font-semibold">{{ item.raw_material?.sku }} — {{ item.raw_material?.name }}</p>
                <p v-if="item.raw_material?.is_deleted" class="text-[10px] text-error">Bahan terhapus</p>
              </td>
              <td class="px-4 py-2.5 text-right tabular-nums">
                {{ formatQty(item.sent_qty, item.base_unit?.code) }}
              </td>
              <td class="px-4 py-2.5 text-right tabular-nums">
                {{ item.received_qty === null ? '—' : formatQty(item.received_qty, item.base_unit?.code) }}
              </td>
              <td class="px-4 py-2.5 text-right tabular-nums">
                {{ item.shortage_qty === null ? '—' : formatQty(item.shortage_qty, item.base_unit?.code) }}
              </td>
              <td class="px-4 py-2.5">
                {{ item.discrepancy_reason ? DISCREPANCY_REASON_LABELS[item.discrepancy_reason] : '—' }}
              </td>
              <td v-if="canViewCosts" class="px-4 py-2.5 text-right tabular-nums">
                {{ formatRp(item.line_value) }}
                <span v-if="item.is_unvalued" class="ml-1 rounded bg-warning/15 px-1.5 py-0.5 text-[9px] font-bold text-warning">
                  Belum bernilai
                </span>
              </td>
            </tr>
          </tbody>
        </table>
      </section>

      <section
        v-if="current.notes || current.discrepancy_notes || current.cancel_reason"
        class="grid gap-3 md:grid-cols-3"
      >
        <div v-if="current.notes" class="rounded-2xl border border-white/60 bg-white/40 p-4 text-xs">
          <p class="text-[10px] font-bold uppercase text-text-secondary">Catatan</p>
          <p class="mt-1">{{ current.notes }}</p>
        </div>
        <div v-if="current.discrepancy_notes" class="rounded-2xl border border-white/60 bg-white/40 p-4 text-xs">
          <p class="text-[10px] font-bold uppercase text-text-secondary">Catatan Selisih</p>
          <p class="mt-1">{{ current.discrepancy_notes }}</p>
        </div>
        <div v-if="current.cancel_reason" class="rounded-2xl border border-white/60 bg-white/40 p-4 text-xs">
          <p class="text-[10px] font-bold uppercase text-text-secondary">Alasan Batal</p>
          <p class="mt-1">{{ current.cancel_reason }}</p>
        </div>
      </section>

      <section
        v-if="current.status === 'in_transit' && isDestinationActive"
        data-testid="transfer-receive-panel"
        aria-label="Terima transfer stok"
        class="space-y-4 rounded-2xl border border-custom-border bg-surface p-5"
      >
        <div>
          <h2 class="text-sm font-bold">Penerimaan Transfer</h2>
          <p class="text-[11px] text-text-secondary">
            Isi jumlah aktual yang diterima. Selisih wajib menyertakan alasan dan penyelesaian.
          </p>
        </div>

        <div class="space-y-3">
          <div
            v-for="item in items"
            :key="`receive-${item.id}`"
            class="rounded-xl border border-custom-border/70 p-3"
          >
            <p class="text-xs font-semibold">
              {{ item.raw_material?.sku }} — {{ item.raw_material?.name }}
              <span class="text-text-secondary">(kirim {{ formatQty(item.sent_qty, item.base_unit?.code) }})</span>
            </p>
            <div class="mt-2 grid gap-3 md:grid-cols-3">
              <label class="text-[11px] font-semibold text-text-secondary">
                Diterima
                <input
                  v-model="ensureReceiveState(item).received_qty"
                  type="number"
                  min="0"
                  step="any"
                  :aria-label="`Jumlah diterima ${item.raw_material?.name ?? item.raw_material_id}`"
                  class="mt-1 block w-full rounded-lg border border-white/70 bg-white/70 px-3 py-2 text-sm"
                />
              </label>
              <div class="text-[11px] font-semibold text-text-secondary">
                Selisih (shortage)
                <p
                  class="mt-1 rounded-lg border border-white/70 bg-background/40 px-3 py-2 text-sm tabular-nums"
                  :class="Number(shortageFor(item)) > 0 ? 'text-error font-bold' : ''"
                  :data-testid="`shortage-preview-${item.id}`"
                >
                  {{ formatQty(shortageFor(item), item.base_unit?.code) }}
                </p>
              </div>
              <label
                v-if="Number(shortageFor(item)) > 0"
                class="text-[11px] font-semibold text-text-secondary"
              >
                Alasan selisih
                <select
                  v-model="ensureReceiveState(item).discrepancy_reason"
                  :aria-label="`Alasan selisih ${item.raw_material?.name ?? item.raw_material_id}`"
                  class="mt-1 block w-full rounded-lg border border-white/70 bg-white/70 px-3 py-2 text-sm"
                >
                  <option value="">Pilih alasan</option>
                  <option v-for="reason in reasons" :key="reason" :value="reason">
                    {{ DISCREPANCY_REASON_LABELS[reason] }}
                  </option>
                </select>
              </label>
            </div>
          </div>
        </div>

        <div v-if="hasShortage" class="space-y-2">
          <p class="text-[11px] font-semibold text-text-secondary">Penyelesaian selisih</p>
          <div class="flex flex-wrap gap-4">
            <label
              v-for="resolution in resolutions"
              :key="resolution"
              class="flex items-center gap-2 text-xs font-semibold"
            >
              <input
                v-model="discrepancyResolution"
                type="radio"
                name="discrepancy_resolution"
                :value="resolution"
                :aria-label="DISCREPANCY_RESOLUTION_LABELS[resolution]"
              />
              {{ DISCREPANCY_RESOLUTION_LABELS[resolution] }}
            </label>
          </div>
          <label class="block text-[11px] font-semibold text-text-secondary">
            Catatan selisih
            <textarea
              v-model="discrepancyNotes"
              aria-label="Catatan selisih"
              rows="2"
              class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm"
            />
          </label>
        </div>

        <button
          type="button"
          data-testid="transfer-receive-submit"
          class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-surface disabled:opacity-50"
          :disabled="isSaving"
          @click="submitReceive"
        >
          {{ isSaving ? 'Memproses...' : 'Terima Transfer' }}
        </button>
      </section>

      <section
        v-if="canCancel"
        class="space-y-3 rounded-2xl border border-custom-border bg-surface p-5"
      >
        <h2 class="text-sm font-bold">Batalkan Transfer</h2>
        <label class="block text-[11px] font-semibold text-text-secondary">
          Alasan pembatalan
          <textarea
            v-model="cancelReason"
            aria-label="Alasan pembatalan transfer"
            rows="2"
            class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm"
            placeholder="Minimal 3 karakter"
          />
        </label>
        <button
          type="button"
          data-testid="transfer-cancel-submit"
          class="rounded-xl border border-error/40 px-4 py-2 text-xs font-bold text-error disabled:opacity-50"
          :disabled="isSaving"
          @click="submitCancel"
        >
          Batalkan Transfer
        </button>
        <p v-if="current.status === 'in_transit'" class="text-[11px] text-text-secondary">
          Pembatalan in-transit hanya oleh admin/manager dan mengembalikan seluruh jumlah ke outlet sumber.
        </p>
      </section>

      <section
        v-if="isTerminal"
        class="rounded-2xl border border-white/60 bg-white/40 p-4 text-xs text-text-secondary"
      >
        Transfer selesai dengan status {{ TRANSFER_STATUS_LABELS[current.status] }}.
      </section>

      <section data-testid="transfer-event-timeline" class="rounded-2xl border border-white/60 bg-white/40 p-5">
        <h2 class="mb-3 text-sm font-bold">Riwayat Transfer</h2>
        <ol class="space-y-2">
          <li
            v-for="event in current.events ?? []"
            :key="event.id"
            data-testid="transfer-event"
            class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-custom-border/60 bg-white/50 px-3 py-2 text-xs"
          >
            <span class="font-semibold">
              {{ TRANSFER_EVENT_LABELS[event.event_type] ?? event.event_type }}
              <span class="font-normal text-text-secondary">· {{ event.actor?.name ?? event.actor_id }}</span>
            </span>
            <span class="text-[11px] text-text-secondary">{{ formatDate(event.created_at) }}</span>
          </li>
        </ol>
      </section>
    </template>
  </div>
</template>
