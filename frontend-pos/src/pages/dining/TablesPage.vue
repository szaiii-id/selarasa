<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useDiningStore } from '@/features/dining/stores/diningStore';
import { useCatalogStore } from '@/features/cashier/stores/catalogStore';
import OpenBillPanel from '@/features/dining/components/OpenBillPanel.vue';
import KitchenOrderTicket from '@/features/dining/components/KitchenOrderTicket.vue';
import ProformaBillReceipt from '@/features/dining/components/ProformaBillReceipt.vue';
import CheckoutDrawer from '@/features/order/components/CheckoutDrawer.vue';
import OrderReceipt from '@/features/order/components/OrderReceipt.vue';
import { usePrintService } from '@/features/printing/services/printService';
import { useOfflineStore } from '@/features/offline/stores/offlineStore';
import { formatRupiah, toMinorUnits } from '@shared/utils/money';
import type { DiningTableActiveBill, DiningTableSummary, OpenBillKotTicket } from '@shared/types/dining';
import type { PosOrder } from '@shared/types/order';

const router = useRouter();
const diningStore = useDiningStore();
const catalogStore = useCatalogStore();
const offlineStore = useOfflineStore();
const printService = usePrintService();

const activeAreaId = ref<number | null>(null);
const channelId = ref<number | null>(null);
const isPanelOpen = ref(false);
const billPickerTable = ref<DiningTableSummary | null>(null);
const kotTicket = ref<OpenBillKotTicket | null>(null);
const showProforma = ref(false);
const settleBillId = ref<number | null>(null);
const resumeIntentUuid = ref<string | null>(null);
const receiptOrder = ref<PosOrder | null>(null);
const isReceiptOpen = ref(false);

const allTables = computed<DiningTableSummary[]>(() => diningStore.areas.flatMap((area) => area.tables));
const visibleAreas = computed(() =>
  activeAreaId.value === null ? diningStore.areas : diningStore.areas.filter((area) => area.id === activeAreaId.value),
);

const activeBill = computed(() => diningStore.activeBill);

const tableActiveBills = (table: DiningTableSummary): DiningTableActiveBill[] => {
  const activeBills = table.active_bills ?? [];
  if (activeBills.length > 0) return activeBills;

  if (table.active_bill_id === null) return [];

  return [
    {
      id: table.active_bill_id,
      bill_number: `Bill #${table.active_bill_id}`,
      status: 'open',
      bill_printed_at: table.status === 'bill_printed' ? table.opened_at : null,
      running_subtotal: table.running_subtotal,
    },
  ];
};

const tableHasEqualSplit = (table: DiningTableSummary): boolean =>
  tableActiveBills(table).some((bill) => bill.is_equal_split_share === true);

const tableSplitBadgeText = (table: DiningTableSummary): string =>
  tableHasEqualSplit(table)
    ? `Bagi Rata · ${table.active_bills_count} bagian`
    : `Split · ${table.active_bills_count} tagihan`;

const openTables = async (): Promise<void> => {
  await diningStore.loadAreas();
  await diningStore.loadBills();
  await catalogStore.loadChannels();
  channelId.value = catalogStore.activeChannelId ?? catalogStore.channels[0]?.id ?? null;
};

onMounted(openTables);

const selectTable = async (table: DiningTableSummary): Promise<void> => {
  if (offlineStore.isOffline) return;

  const activeBills = tableActiveBills(table);

  if (activeBills.length > 1) {
    billPickerTable.value = table;
    return;
  }

  const activeBillId = activeBills[0]?.id ?? table.active_bill_id;

  if (activeBillId !== null && activeBillId !== undefined) {
    if (await diningStore.loadBill(activeBillId)) {
      billPickerTable.value = null;
      isPanelOpen.value = true;
    }
    return;
  }

  if (channelId.value === null) return;

  if (await diningStore.openBill({ channel_id: channelId.value, dining_table_id: table.id })) {
    isPanelOpen.value = true;
  }
};

const chooseTableBill = async (billId: number): Promise<void> => {
  if (await diningStore.loadBill(billId)) {
    billPickerTable.value = null;
    isPanelOpen.value = true;
  }
};

const closeBillPicker = (): void => {
  billPickerTable.value = null;
};

const openHold = async (): Promise<void> => {
  if (offlineStore.isOffline || channelId.value === null) return;

  if (await diningStore.openBill({ channel_id: channelId.value, dining_table_id: null, guest_label: 'Hold / Takeaway' })) {
    isPanelOpen.value = true;
  }
};

const closePanel = (): void => {
  isPanelOpen.value = false;
  diningStore.activeBill = null;
  void diningStore.loadAreas();
};

const showKot = (ticket: OpenBillKotTicket): void => {
  kotTicket.value = ticket;
  const bill = activeBill.value;
  if (bill) {
    void printService.printDocument({
      document_type: 'kot',
      open_bill_id: bill.id,
      round_no: ticket.round_no,
    });
  }
};

const showProformaReceipt = (): void => {
  showProforma.value = true;
  const bill = activeBill.value;
  if (bill) {
    void printService.printDocument({ document_type: 'proforma', open_bill_id: bill.id });
  }
};

const handleVoided = (itemId: number): void => {
  void printService.printDocument({ document_type: 'void', open_bill_item_id: itemId });
};

const pay = (billId: number): void => {
  const bill = activeBill.value;
  resumeIntentUuid.value =
    bill && bill.id === billId && bill.payment_intent ? bill.payment_intent.uuid : null;
  settleBillId.value = billId;
};

const closeCheckout = (): void => {
  const billId = settleBillId.value;
  settleBillId.value = null;
  resumeIntentUuid.value = null;

  if (billId !== null && activeBill.value?.id === billId) {
    void diningStore.loadBill(billId);
  }
};

const onPaid = (order: PosOrder): void => {
  settleBillId.value = null;
  resumeIntentUuid.value = null;
  billPickerTable.value = null;
  isPanelOpen.value = false;
  receiptOrder.value = order;
  isReceiptOpen.value = true;
  if (order.id) {
    void printService.printDocument({ document_type: 'receipt', order_id: order.id });
  }
  void diningStore.loadAreas();
};

const statusClass = (status: string): string => ({
  available: 'border-emerald-300 bg-emerald-50/70',
  occupied: 'border-primary/40 bg-primary/5',
  bill_printed: 'border-amber-300 bg-amber-50/70',
}[status] ?? 'border-custom-border bg-white/50');

const print = (): void => window.print();
</script>

<template>
  <div class="absolute inset-0 flex flex-col gap-4 pb-6 pr-4 lg:pr-6">
    <header class="flex flex-wrap items-end gap-3">
      <button type="button" class="rounded-xl border border-custom-border px-4 py-2 text-xs font-semibold hover:bg-white/60" @click="router.push({ name: 'Home' })">
        ← Katalog
      </button>

      <label class="text-[11px]">
        <span class="font-semibold">Kanal</span>
        <select v-model="channelId" class="mt-1 block rounded-xl border border-custom-border bg-surface px-3 py-2 text-xs">
          <option v-for="channel in catalogStore.channels" :key="channel.id" :value="channel.id">{{ channel.name }}</option>
        </select>
      </label>

      <button
        type="button"
        data-testid="open-hold-btn"
        class="rounded-xl border border-custom-border px-4 py-2 text-xs font-semibold hover:bg-white/60 disabled:opacity-40"
        :disabled="offlineStore.isOffline"
        @click="openHold"
      >
        + Hold Order (Tanpa Meja)
      </button>

      <div class="ml-auto flex flex-wrap gap-2">
        <button
          type="button"
          class="rounded-xl border px-3 py-1.5 text-[11px] font-semibold"
          :class="activeAreaId === null ? 'border-primary bg-primary/10 text-primary' : 'border-custom-border'"
          @click="activeAreaId = null"
        >
          Semua
        </button>
        <button
          v-for="area in diningStore.areas"
          :key="area.id"
          type="button"
          class="rounded-xl border px-3 py-1.5 text-[11px] font-semibold"
          :class="activeAreaId === area.id ? 'border-primary bg-primary/10 text-primary' : 'border-custom-border'"
          @click="activeAreaId = area.id"
        >
          {{ area.name }}
        </button>
      </div>
    </header>

    <p v-if="offlineStore.isOffline" data-testid="tables-offline-banner" class="rounded-xl border border-warning/30 bg-warning/10 p-3 text-xs font-semibold text-warning">
      Mode offline — Open Bill, Split Bill, dan pindah meja membutuhkan koneksi internet.
    </p>

    <p v-if="diningStore.error" class="rounded-xl border border-error/30 bg-error/5 p-3 text-xs font-semibold text-error">
      {{ diningStore.error.message }}
    </p>

    <section class="flex-1 space-y-4 overflow-y-auto">
      <div v-for="area in visibleAreas" :key="area.id">
        <h2 class="mb-2 text-xs font-bold uppercase tracking-wider text-text-secondary">{{ area.name }}</h2>
        <div class="grid grid-cols-2 gap-3 md:grid-cols-4 xl:grid-cols-6">
          <button
            v-for="table in area.tables"
            :key="table.id"
            type="button"
            class="rounded-2xl border p-3 text-left transition hover:shadow-sm"
            :class="statusClass(table.status)"
            :data-table-status="table.status"
            :data-table-code="table.code"
            :disabled="offlineStore.isOffline"
            @click="selectTable(table)"
          >
            <p class="text-sm font-black">{{ table.code }}</p>
            <p class="text-[10px] text-text-secondary">{{ table.name }} · {{ table.capacity }} org</p>
            <p class="mt-1 text-[10px] font-bold uppercase" :class="table.status === 'available' ? 'text-emerald-600' : table.status === 'bill_printed' ? 'text-amber-600' : 'text-primary'">
              {{ table.status === 'available' ? 'Kosong' : table.status === 'bill_printed' ? 'Bill Dicetak' : 'Terisi' }}
            </p>
            <p v-if="table.status !== 'available'" class="mt-1 text-[10px] tabular-nums text-text-secondary">
              {{ formatRupiah(toMinorUnits(table.running_subtotal)) }}
            </p>
            <p v-if="table.guest_label" class="text-[10px] text-text-secondary truncate">{{ table.guest_label }}</p>
            <span
              v-if="table.active_bills_count > 1"
              data-testid="table-split-badge"
              class="mt-1 inline-flex rounded-full bg-primary/10 px-2 py-0.5 text-[9px] font-bold text-primary"
            >
              {{ tableSplitBadgeText(table) }}
            </span>
            <span
              v-if="table.status === 'bill_printed'"
              data-testid="table-printed-badge"
              class="mt-1 inline-flex rounded-full bg-amber-100 px-2 py-0.5 text-[9px] font-bold text-amber-700"
            >
              Perlu Cetak Ulang
            </span>
          </button>
        </div>
      </div>
    </section>

    <!-- Multi-bill table picker -->
    <div
      v-if="billPickerTable"
      data-testid="table-bill-picker"
      class="fixed inset-0 z-[150] flex items-center justify-center bg-black/40 p-4"
      @click.self="closeBillPicker"
    >
      <div class="w-full max-w-md space-y-3 rounded-2xl bg-surface p-5 shadow-2xl">
        <header class="flex items-start justify-between gap-3">
          <div>
            <h2 class="text-sm font-bold">Pilih Tagihan · {{ billPickerTable.code }}</h2>
            <p class="text-[11px] text-text-secondary">
              {{ billPickerTable.name }} · {{ billPickerTable.active_bills_count }} tagihan aktif
            </p>
          </div>
          <button
            type="button"
            class="rounded-xl border border-custom-border px-3 py-1.5 text-[11px] font-semibold"
            @click="closeBillPicker"
          >
            Tutup
          </button>
        </header>

        <div class="space-y-2">
          <button
            v-for="tableBill in tableActiveBills(billPickerTable)"
            :key="tableBill.id"
            type="button"
            data-testid="bill-picker-option"
            :data-bill-id="tableBill.id"
            class="flex w-full flex-wrap items-center justify-between gap-2 rounded-xl border border-custom-border bg-background/40 p-3 text-left text-[11px] hover:border-primary/50 hover:bg-primary/5"
            @click="chooseTableBill(tableBill.id)"
          >
            <span class="font-bold">{{ tableBill.bill_number }}</span>
            <span
              v-if="tableBill.is_equal_split_share && tableBill.equal_split_index != null"
              data-testid="bill-picker-equal-share"
              class="rounded-full bg-primary/10 px-2 py-0.5 text-[10px] font-bold text-primary"
            >
              Bagian {{ tableBill.equal_split_index }}/{{ tableBill.equal_split_count }}
            </span>
            <span class="tabular-nums font-semibold">{{ formatRupiah(toMinorUnits(tableBill.running_subtotal)) }}</span>
            <span v-if="tableBill.bill_printed_at" class="w-full text-[10px] font-semibold text-amber-700">
              Tercetak · Perlu Cetak Ulang
            </span>
          </button>
        </div>
      </div>
    </div>

    <OpenBillPanel
      v-if="isPanelOpen && activeBill"
      :bill="activeBill"
      :tables="allTables"
      :bills="diningStore.bills"
      @close="closePanel"
      @kot="showKot"
      @proforma="showProformaReceipt"
      @voided="handleVoided"
      @settle="pay"
    />

    <!-- KOT -->
    <div v-if="kotTicket" data-testid="kot-modal" class="fixed inset-0 z-[160] flex items-center justify-center bg-black/40 p-4">
      <div class="max-h-full w-full max-w-sm overflow-y-auto rounded-2xl bg-surface p-6 shadow-2xl">
        <KitchenOrderTicket :ticket="kotTicket" />
        <div class="mt-4 flex gap-2 print:hidden">
          <button type="button" class="flex-1 rounded-xl border border-custom-border px-3 py-2 text-xs font-semibold" @click="print">Cetak KOT</button>
          <button type="button" class="flex-1 rounded-xl bg-primary px-3 py-2 text-xs font-bold text-surface" @click="kotTicket = null">Tutup</button>
        </div>
      </div>
    </div>

    <!-- Proforma -->
    <div v-if="showProforma && activeBill" data-testid="proforma-modal" class="fixed inset-0 z-[160] flex items-center justify-center bg-black/40 p-4">
      <div class="max-h-full w-full max-w-sm overflow-y-auto rounded-2xl bg-surface p-6 shadow-2xl">
        <ProformaBillReceipt :bill="activeBill" />
        <div class="mt-4 flex gap-2 print:hidden">
          <button type="button" class="flex-1 rounded-xl border border-custom-border px-3 py-2 text-xs font-semibold" @click="print">Cetak Bill</button>
          <button type="button" class="flex-1 rounded-xl bg-primary px-3 py-2 text-xs font-bold text-surface" @click="showProforma = false">Tutup</button>
        </div>
      </div>
    </div>

    <CheckoutDrawer
      v-if="settleBillId !== null"
      :is-open="settleBillId !== null"
      :channel-id="null"
      :lines="[]"
      mode="settle-open-bill"
      :open-bill-id="settleBillId"
      :bill-version="activeBill?.version ?? null"
      :resume-intent-uuid="resumeIntentUuid"
      @close="closeCheckout"
      @paid="onPaid"
    />

    <OrderReceipt :is-open="isReceiptOpen" :order="receiptOrder" @close="isReceiptOpen = false" />
  </div>
</template>
