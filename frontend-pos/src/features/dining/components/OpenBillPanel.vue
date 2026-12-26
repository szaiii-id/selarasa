<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useDiningStore } from '@/features/dining/stores/diningStore';
import { useCatalogStore } from '@/features/cashier/stores/catalogStore';
import { formatRupiah, toMinorUnits } from '@shared/utils/money';
import { allocateEqualSplitGrandTotals } from '../utils/equalSplitPreview';
import type {
  DiningTableSummary,
  OpenBill,
  OpenBillItemLine,
  OpenBillKotTicket,
} from '@shared/types/dining';

const props = defineProps<{
  bill: OpenBill;
  tables: DiningTableSummary[];
  bills: OpenBill[];
}>();

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'kot', ticket: OpenBillKotTicket): void;
  (e: 'proforma'): void;
  (e: 'voided', itemId: number): void;
  (e: 'settle', billId: number): void;
}>();

const diningStore = useDiningStore();
const catalogStore = useCatalogStore();

const search = ref('');
const showCatalog = ref(false);
const selectedVariantId = ref<number | null>(null);
const selectedOptions = ref<Record<number, number[]>>({});

const targetTableId = ref<number | null>(null);
const mergeSourceId = ref<number | null>(null);

const voidingItemId = ref<number | null>(null);
const voidReason = ref('');
const approvalUsername = ref('');
const approvalPin = ref('');

const cancelling = ref(false);
const splitMode = ref(false);
const selectedSplitIds = ref<number[]>([]);
const splitQuantities = ref<Record<number, number>>({});
const showSplitDialog = ref(false);
const splitReason = ref('');

const showEqualSplitDialog = ref(false);
const equalParts = ref(2);
const equalReason = ref('');
const equalApprovalUsername = ref('');
const equalApprovalPin = ref('');

const bill = computed(() => diningStore.activeBill ?? props.bill);
const isEqualSplitShare = computed(
  () => bill.value?.is_equal_split_share === true || bill.value?.equal_split_parent_bill_id != null,
);
const isEqualSplitParent = computed(() => bill.value?.is_equal_split_parent === true);
const isEqualSplitGroup = computed(
  () =>
    isEqualSplitShare.value
    || siblings.value.some((sibling) => sibling.is_equal_split_share === true),
);

const drafts = computed(() => bill.value?.items.filter((item) => item.status === 'draft') ?? []);
const firedItems = computed(() => bill.value?.items.filter((item) => item.status === 'fired') ?? []);
const siblings = computed(() => bill.value?.sibling_bills ?? []);
const hasSplitSiblings = computed(
  () =>
    (bill.value?.is_split_group ?? false)
    || siblings.value.length > 0
    || (bill.value?.active_siblings_count ?? 0) > 0,
);
const groupBillCount = computed(
  () => 1 + (bill.value?.active_siblings_count ?? siblings.value.length),
);
const equalPartsCount = computed(() => bill.value?.equal_split_count ?? groupBillCount.value);
const groupBadgeText = computed(() =>
  isEqualSplitGroup.value
    ? `Bagi Rata · ${equalPartsCount.value} bagian`
    : `Grup ${groupBillCount.value} tagihan`,
);
const headerBillBadge = computed(() => {
  if (isEqualSplitShare.value && bill.value?.equal_split_index != null) {
    return `Bagian ${bill.value.equal_split_index}/${equalPartsCount.value}`;
  }

  return null;
});
const firedRounds = computed(() => {
  const groups = new Map<number, OpenBillItemLine[]>();

  for (const item of bill.value?.items.filter((row) => row.status !== 'draft') ?? []) {
    const round = item.round_no ?? 0;
    groups.set(round, [...(groups.get(round) ?? []), item]);
  }

  return [...groups.entries()].sort(([a], [b]) => a - b);
});

const variants = computed(() =>
  catalogStore.products
    .flatMap((product) => product.variants.map((variant) => ({ product, variant })))
    .filter(({ product, variant }) =>
      `${product.name} ${variant.name} ${variant.sku}`.toLowerCase().includes(search.value.trim().toLowerCase()),
    )
    .slice(0, 24),
);

const selectedPair = computed(() =>
  variants.value.find((row) => row.variant.id === selectedVariantId.value) ?? null,
);

const availableTables = computed(() => props.tables.filter((table) => table.status === 'available'));
const mergeCandidates = computed(() => {
  const current = bill.value;
  if (!current) return [];

  const candidates = new Map<number, { id: number; bill_number: string }>();

  for (const row of props.bills) {
    if (row.id !== current.id) candidates.set(row.id, row);
  }

  for (const sibling of siblings.value) {
    if (sibling.id !== current.id && !candidates.has(sibling.id)) {
      candidates.set(sibling.id, sibling);
    }
  }

  return [...candidates.values()];
});

const approval = computed(() =>
  approvalUsername.value.trim() !== '' && approvalPin.value.length === 6
    ? { username: approvalUsername.value.trim(), pin: approvalPin.value }
    : undefined,
);

const money = (value?: string | null): string => formatRupiah(toMinorUnits(value ?? '0.00'));

const selectedSplitItems = computed(() =>
  firedItems.value.filter((item) => selectedSplitIds.value.includes(item.id)),
);

const splitQtyFor = (item: OpenBillItemLine): number => {
  if (item.quantity <= 1) return 1;
  const current = splitQuantities.value[item.id];
  return current == null ? 1 : Math.min(Math.max(current, 1), item.quantity);
};

const selectedSplitUnits = computed(() =>
  selectedSplitItems.value.reduce((total, item) => total + splitQtyFor(item), 0),
);

const totalFiredUnits = computed(() =>
  firedItems.value.reduce((total, item) => total + item.quantity, 0),
);

const partialLineSubtotal = (item: OpenBillItemLine, qty: number): bigint => {
  const full = toMinorUnits(item.line_subtotal);

  if (qty >= item.quantity) return full;

  return (full * BigInt(qty)) / BigInt(item.quantity);
};

const selectedSplitTotal = computed(() =>
  selectedSplitItems.value.reduce(
    (total, item) => total + partialLineSubtotal(item, splitQtyFor(item)),
    0n,
  ),
);

const splitWouldEmptySource = computed(
  () => firedItems.value.length > 0 && selectedSplitUnits.value >= totalFiredUnits.value,
);

const canOpenSplitDialog = computed(
  () =>
    selectedSplitItems.value.length > 0
    && drafts.value.length === 0
    && !splitWouldEmptySource.value
    && !diningStore.isSubmitting
    && !hasActivePaymentIntent.value,
);

const printedBill = computed(() => bill.value?.proforma.printed_at != null);

const splitReasonValid = computed(() => {
  const length = splitReason.value.trim().length;

  return printedBill.value ? length >= 5 && length <= 255 : length <= 255;
});

const canConfirmSplit = computed(
  () => canOpenSplitDialog.value && splitReasonValid.value,
);

const canOpenEqualSplit = computed(
  () =>
    !isEqualSplitShare.value
    && !isEqualSplitParent.value
    && firedItems.value.length > 0
    && drafts.value.length === 0
    && !diningStore.isSubmitting
    && !hasActivePaymentIntent.value,
);

const equalPartsValid = computed(
  () => Number.isInteger(equalParts.value) && equalParts.value >= 2 && equalParts.value <= 20,
);

const equalQuoteReady = computed(
  () => diningStore.quote !== null && diningStore.quote.bill_id === bill.value?.id,
);

const equalPreviewTotals = computed(() => {
  if (!equalPartsValid.value || !equalQuoteReady.value || diningStore.quote === null) return [];

  return allocateEqualSplitGrandTotals(diningStore.quote.grand_total, equalParts.value);
});

const equalReasonValid = computed(() => {
  const length = equalReason.value.trim().length;

  return printedBill.value ? length >= 5 && length <= 255 : length <= 255;
});

const equalApproval = computed(() =>
  equalApprovalUsername.value.trim() !== '' && equalApprovalPin.value.length === 6
    ? { username: equalApprovalUsername.value.trim(), pin: equalApprovalPin.value }
    : undefined,
);

const canConfirmEqualSplit = computed(
  () =>
    canOpenEqualSplit.value
    && equalPartsValid.value
    && equalQuoteReady.value
    && equalPreviewTotals.value.length > 0
    && equalReasonValid.value
    && !diningStore.isQuoting,
);

const activePaymentIntent = computed(() => bill.value?.payment_intent ?? null);
const hasActivePaymentIntent = computed(() => activePaymentIntent.value !== null);
const activePaymentIntentStatus = computed(() => activePaymentIntent.value?.status ?? '');

const canMoveTable = computed(() => !hasSplitSiblings.value && !hasActivePaymentIntent.value);
const canUseGroupMove = computed(() => hasSplitSiblings.value || isEqualSplitShare.value);
const canMoveGroup = computed(
  () => canUseGroupMove.value && !hasActivePaymentIntent.value && !diningStore.isSubmitting,
);

onMounted(async () => {
  catalogStore.activeChannelId = bill.value?.channel.id ?? null;
  await catalogStore.loadProducts({ channel_id: bill.value?.channel.id ?? undefined });
});

const pickVariant = (variantId: number): void => {
  if (hasActivePaymentIntent.value) return;
  const pair = variants.value.find((row) => row.variant.id === variantId);

  if (pair && pair.variant.modifier_groups.length > 0) {
    selectedVariantId.value = variantId;
    selectedOptions.value = Object.fromEntries(pair.variant.modifier_groups.map((group) => [group.id, []]));
    return;
  }

  void diningStore.addItem(variantId);
};

const confirmOptions = async (): Promise<void> => {
  if (selectedVariantId.value === null || hasActivePaymentIntent.value) return;

  const optionIds = Object.values(selectedOptions.value).flat();
  await diningStore.addItem(selectedVariantId.value, optionIds);
  selectedVariantId.value = null;
  selectedOptions.value = {};
};

const toggleOption = (groupId: number, optionId: number, single: boolean): void => {
  const current = selectedOptions.value[groupId] ?? [];
  selectedOptions.value[groupId] = single
    ? (current.includes(optionId) ? [] : [optionId])
    : (current.includes(optionId) ? current.filter((id) => id !== optionId) : [...current, optionId]);
};

const fire = async (): Promise<void> => {
  if (hasActivePaymentIntent.value) return;

  if (await diningStore.fire() && diningStore.lastKot) {
    emit('kot', diningStore.lastKot);
  }
};

const submitVoid = async (): Promise<void> => {
  if (voidingItemId.value === null || hasActivePaymentIntent.value) return;
  const itemId = voidingItemId.value;

  if (await diningStore.voidItem(itemId, voidReason.value.trim(), approval.value)) {
    voidingItemId.value = null;
    voidReason.value = '';
    approvalUsername.value = '';
    approvalPin.value = '';
    emit('voided', itemId);
  }
};

const move = async (): Promise<void> => {
  if (!canMoveTable.value) return;

  if (await diningStore.moveTable(targetTableId.value)) {
    targetTableId.value = null;
  }
};

const moveGroup = async (): Promise<void> => {
  if (!canMoveGroup.value) return;

  if (await diningStore.moveGroup(targetTableId.value)) {
    targetTableId.value = null;
  }
};

const merge = async (): Promise<void> => {
  if (mergeSourceId.value === null || hasActivePaymentIntent.value) return;
  await diningStore.mergeInto(mergeSourceId.value, approval.value);
};

const clearSplitState = (): void => {
  splitMode.value = false;
  selectedSplitIds.value = [];
  splitQuantities.value = {};
  showSplitDialog.value = false;
  splitReason.value = '';
};

const toggleSplitMode = (): void => {
  if (hasActivePaymentIntent.value) return;

  if (splitMode.value) {
    clearSplitState();
    return;
  }

  splitMode.value = true;
};

const toggleSplitItem = (item: OpenBillItemLine): void => {
  if (selectedSplitIds.value.includes(item.id)) {
    selectedSplitIds.value = selectedSplitIds.value.filter((id) => id !== item.id);
    delete splitQuantities.value[item.id];
    return;
  }

  selectedSplitIds.value = [...selectedSplitIds.value, item.id];
  splitQuantities.value[item.id] = item.quantity > 1 ? 1 : item.quantity;
};

const adjustSplitQty = (item: OpenBillItemLine, delta: number): void => {
  if (!selectedSplitIds.value.includes(item.id)) return;

  const next = Math.min(Math.max(splitQtyFor(item) + delta, 1), item.quantity);
  splitQuantities.value[item.id] = next;
};

const openSplitDialog = (): void => {
  if (!canOpenSplitDialog.value) return;

  splitReason.value = '';
  diningStore.error = null;
  showSplitDialog.value = true;
};

const closeSplitDialog = (): void => {
  if (diningStore.isSubmitting) return;

  showSplitDialog.value = false;
};

const confirmSplit = async (): Promise<void> => {
  if (!canConfirmSplit.value || hasActivePaymentIntent.value) return;

  const success = await diningStore.splitBill(
    selectedSplitItems.value.map((item) =>
      item.quantity > 1
        ? { open_bill_item_id: item.id, qty: splitQtyFor(item) }
        : item.id,
    ),
    splitReason.value.trim(),
    approval.value,
  );

  if (success) {
    clearSplitState();
  }
};

const openEqualSplitDialog = async (): Promise<void> => {
  if (!canOpenEqualSplit.value) return;

  equalParts.value = 2;
  equalReason.value = '';
  equalApprovalUsername.value = '';
  equalApprovalPin.value = '';
  diningStore.error = null;
  showEqualSplitDialog.value = true;
  await diningStore.loadQuote(bill.value.id);
};

const closeEqualSplitDialog = (): void => {
  if (diningStore.isSubmitting) return;

  showEqualSplitDialog.value = false;
  equalReason.value = '';
  equalApprovalUsername.value = '';
  equalApprovalPin.value = '';
  diningStore.error = null;
};

const confirmEqualSplit = async (): Promise<void> => {
  if (!canConfirmEqualSplit.value || hasActivePaymentIntent.value) return;

  const success = await diningStore.equalSplit(
    equalParts.value,
    equalReason.value.trim(),
    printedBill.value ? equalApproval.value : undefined,
  );

  if (success) {
    showEqualSplitDialog.value = false;
  }
};

const switchBill = async (billId: number): Promise<void> => {
  if (billId === bill.value?.id || diningStore.isSubmitting) return;

  clearSplitState();
  await diningStore.loadBill(billId);
};

watch(
  () => bill.value?.id,
  () => {
    clearSplitState();
    showEqualSplitDialog.value = false;
  },
);

const cancel = async (): Promise<void> => {
  if (hasActivePaymentIntent.value) return;

  if (await diningStore.cancelBill('Dibatalkan oleh kasir', approval.value)) {
    cancelling.value = false;
    emit('close');
  }
};

const proforma = async (): Promise<void> => {
  if (hasActivePaymentIntent.value) return;

  if (await diningStore.printProforma(approval.value)) {
    emit('proforma');
  }
};
</script>

<template>
  <div v-if="bill" class="fixed inset-0 z-[140] flex justify-end bg-black/40 backdrop-blur-sm" @click.self="emit('close')">
    <aside class="flex h-full w-full max-w-3xl flex-col bg-surface shadow-2xl">
      <header class="flex items-center justify-between border-b border-custom-border p-5">
        <div>
          <div class="flex flex-wrap items-center gap-2">
            <h2 class="text-sm font-bold">Open Bill · {{ bill.bill_number }}</h2>
            <span
              v-if="headerBillBadge"
              data-testid="equal-split-share-badge"
              class="rounded-full bg-primary/10 px-2 py-0.5 text-[10px] font-bold text-primary"
            >
              {{ headerBillBadge }}
            </span>
          </div>
          <p class="text-[11px] text-text-secondary">
            {{ bill.dining_table?.name ?? 'Hold / Takeaway' }} · {{ bill.channel.name }} · v{{ bill.version }}
          </p>
          <div v-if="hasSplitSiblings || isEqualSplitShare" class="mt-2 flex flex-wrap items-center gap-1.5" data-testid="split-siblings">
            <span data-testid="split-group-badge" class="rounded-full bg-primary/10 px-2 py-0.5 text-[10px] font-bold text-primary">
              {{ groupBadgeText }}
            </span>
            <button
              type="button"
              data-testid="sibling-bill-tab"
              :data-bill-id="bill.id"
              class="rounded-full border border-primary bg-primary/10 px-2 py-0.5 text-[10px] font-semibold text-primary"
              @click="switchBill(bill.id)"
            >
              {{ bill.bill_number }}
              <template v-if="isEqualSplitShare && bill.equal_split_index != null">
                · Bagian {{ bill.equal_split_index }}/{{ equalPartsCount }}
              </template>
              · {{ formatRupiah(toMinorUnits(bill.running_subtotal)) }}
            </button>
            <button
              v-for="sibling in siblings"
              :key="sibling.id"
              type="button"
              data-testid="sibling-bill-tab"
              :data-bill-id="sibling.id"
              class="rounded-full border border-custom-border px-2 py-0.5 text-[10px] font-semibold text-text-secondary hover:bg-background/60"
              @click="switchBill(sibling.id)"
            >
              {{ sibling.bill_number }}
              <template v-if="sibling.is_equal_split_share && sibling.equal_split_index != null">
                · Bagian {{ sibling.equal_split_index }}/{{ sibling.equal_split_count }}
              </template>
              · {{ formatRupiah(toMinorUnits(sibling.running_subtotal)) }}
              <span v-if="sibling.bill_printed_at" class="ml-1 text-warning">Tercetak</span>
            </button>
          </div>
        </div>
        <button type="button" class="rounded-xl border border-custom-border px-3 py-1.5 text-[11px] font-semibold" @click="emit('close')">
          Tutup
        </button>
      </header>

      <div class="flex-1 overflow-y-auto p-5 space-y-5">
        <p v-if="diningStore.error" data-testid="dining-error" class="rounded-xl border border-error/30 bg-error/5 p-3 text-[11px] font-semibold text-error">
          {{ diningStore.error.message }}
        </p>

        <div
          v-if="activePaymentIntent"
          data-testid="payment-intent-blocker"
          class="space-y-2 rounded-xl border border-warning/30 bg-warning/5 p-3 text-[11px] text-warning"
        >
          <div class="flex flex-wrap items-center gap-2">
            <span class="font-bold">QRIS Dinamis</span>
            <span
              data-testid="payment-intent-status"
              :data-status="activePaymentIntentStatus"
              class="rounded-full bg-warning/10 px-2 py-0.5 text-[10px] font-bold uppercase"
            >
              {{ activePaymentIntentStatus }}
            </span>
            <span class="tabular-nums font-semibold">
              {{ formatRupiah(toMinorUnits(activePaymentIntent.amount)) }}
            </span>
          </div>
          <p v-if="activePaymentIntentStatus === 'captured_unsettled'">
            Uang diterima — perlu tindak lanjut Back Office, jangan minta bayar ulang.
          </p>
          <p v-else-if="activePaymentIntentStatus === 'captured'">
            Pembayaran diterima, menunggu settlement pesanan.
          </p>
          <p v-else>
            Tagihan terkunci sampai QRIS selesai atau dibatalkan.
          </p>
          <button
            type="button"
            data-testid="resume-qris-intent"
            class="rounded-xl border border-primary/30 bg-surface px-3 py-1.5 text-[11px] font-bold text-primary"
            @click="emit('settle', bill.id)"
          >
            Lanjutkan / Cek QRIS
          </button>
        </div>

        <section
          v-if="isEqualSplitShare"
          data-testid="equal-split-share-view"
          class="space-y-3 rounded-2xl border border-primary/30 bg-primary/5 p-4"
        >
          <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
              <h3 class="text-sm font-bold">
                Bagian {{ bill.equal_split_index ?? 1 }} dari {{ equalPartsCount }}
              </h3>
              <p class="mt-1 text-[11px] text-text-secondary">
                Nominal bagi rata dari tagihan induk. Item asli dan reservasi bahan melekat pada tagihan induk.
              </p>
            </div>
            <span class="rounded-full bg-primary/10 px-2 py-0.5 text-[10px] font-bold text-primary">Bagi Rata</span>
          </div>

          <p class="text-[11px] text-text-secondary">
            Bagian ini tidak dapat ditambah item, di-void, digabung, atau dipisah ulang. Bayar atau batalkan bagian melalui tombol di bawah.
          </p>

          <dl class="space-y-1 rounded-xl bg-surface/70 p-3 text-[11px]">
            <div class="flex justify-between gap-2">
              <dt class="text-text-secondary">Subtotal</dt>
              <dd class="tabular-nums">{{ money(bill.equal_split_allocated_subtotal) }}</dd>
            </div>
            <div class="flex justify-between gap-2">
              <dt class="text-text-secondary">Service charge</dt>
              <dd class="tabular-nums">{{ money(bill.equal_split_allocated_service_charge) }}</dd>
            </div>
            <div class="flex justify-between gap-2">
              <dt class="text-text-secondary">Pajak item</dt>
              <dd class="tabular-nums">{{ money(bill.equal_split_allocated_item_tax) }}</dd>
            </div>
            <div class="flex justify-between gap-2">
              <dt class="text-text-secondary">Pajak service charge</dt>
              <dd class="tabular-nums">{{ money(bill.equal_split_allocated_service_charge_tax) }}</dd>
            </div>
            <div class="flex justify-between gap-2">
              <dt class="text-text-secondary">Total pajak</dt>
              <dd class="tabular-nums">{{ money(bill.equal_split_allocated_tax) }}</dd>
            </div>
            <div class="flex justify-between gap-2">
              <dt class="text-text-secondary">Pembulatan</dt>
              <dd class="tabular-nums">{{ money(bill.equal_split_allocated_rounding) }}</dd>
            </div>
            <div class="flex justify-between gap-2 border-t border-custom-border pt-2 text-xs font-bold">
              <dt>Total bagian</dt>
              <dd data-testid="equal-split-share-grand-total" class="tabular-nums">
                {{ money(bill.equal_split_allocated_grand_total ?? bill.running_subtotal) }}
              </dd>
            </div>
          </dl>
        </section>

        <template v-if="!isEqualSplitShare && !isEqualSplitParent">
        <!-- Draft section -->
        <section class="rounded-2xl border border-custom-border p-4">
          <div class="flex items-center justify-between">
            <h3 class="text-sm font-bold">Draf (belum dikirim)</h3>
            <button type="button" class="rounded-xl border border-custom-border px-3 py-1.5 text-[11px] font-semibold disabled:opacity-40" :disabled="hasActivePaymentIntent" @click="showCatalog = !showCatalog">
              {{ showCatalog ? 'Tutup katalog' : '+ Tambah Item' }}
            </button>
          </div>

          <div v-if="showCatalog" class="mt-3 space-y-3 rounded-xl bg-background/60 p-3">
            <input v-model="search" placeholder="Cari produk / SKU" class="w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-xs" />

            <div class="grid max-h-52 grid-cols-2 gap-2 overflow-y-auto md:grid-cols-3">
              <button
                v-for="row in variants"
                :key="row.variant.id"
                type="button"
                class="rounded-xl border border-custom-border bg-surface p-2 text-left text-[11px] disabled:opacity-40"
                :disabled="row.variant.status !== 'available' || !row.variant.is_orderable"
                @click="pickVariant(row.variant.id)"
              >
                <p class="font-bold truncate">{{ row.product.name }}</p>
                <p class="text-text-secondary truncate">{{ row.variant.name }} · {{ formatRupiah(toMinorUnits(row.variant.price)) }}</p>
              </button>
            </div>

            <div v-if="selectedPair" class="rounded-xl border border-primary/30 bg-primary/5 p-3 space-y-2">
              <p class="text-xs font-bold">{{ selectedPair.product.name }} · {{ selectedPair.variant.name }}</p>
              <fieldset v-for="group in selectedPair.variant.modifier_groups" :key="group.id">
                <legend class="text-[11px] font-semibold">{{ group.name }} ({{ group.effective_min_select }}–{{ group.effective_max_select }})</legend>
                <label v-for="option in group.options" :key="option.id" class="mr-3 inline-flex items-center gap-1 text-[11px]">
                  <input
                    :type="group.selection_type === 'single' ? 'radio' : 'checkbox'"
                    :checked="selectedOptions[group.id]?.includes(option.id)"
                    :disabled="option.status !== 'available'"
                    @change="toggleOption(group.id, option.id, group.selection_type === 'single')"
                  />
                  {{ option.name }}
                </label>
              </fieldset>
              <button type="button" class="rounded-xl bg-primary px-3 py-1.5 text-[11px] font-bold text-surface" @click="confirmOptions">
                Tambahkan
              </button>
            </div>
          </div>

          <p v-if="drafts.length === 0" class="mt-3 text-[11px] text-text-secondary">Tidak ada draf.</p>

          <ul v-else class="mt-3 space-y-2">
            <li v-for="item in drafts" :key="item.id" class="flex flex-wrap items-center justify-between gap-2 rounded-xl bg-background/60 px-3 py-2 text-[11px]">
              <span class="font-semibold">{{ item.product_name }} · {{ item.variant_name }}</span>
              <span class="flex items-center gap-2">
                <button type="button" class="h-6 w-6 rounded border border-custom-border disabled:opacity-40" :disabled="hasActivePaymentIntent" @click="diningStore.updateItemQuantity(item.id, item.quantity - 1)">−</button>
                <span class="tabular-nums">{{ item.quantity }}</span>
                <button type="button" class="h-6 w-6 rounded border border-custom-border disabled:opacity-40" :disabled="hasActivePaymentIntent" @click="diningStore.updateItemQuantity(item.id, item.quantity + 1)">+</button>
                <button type="button" class="text-[10px] font-semibold text-error disabled:opacity-40" :disabled="hasActivePaymentIntent" @click="diningStore.removeItem(item.id)">Hapus</button>
              </span>
              <span class="w-full text-right tabular-nums text-text-secondary">{{ formatRupiah(toMinorUnits(item.line_subtotal)) }}</span>
            </li>
          </ul>

            <button
              type="button"
              data-testid="fire-submit"
              class="mt-3 w-full rounded-xl bg-primary px-4 py-2.5 text-xs font-bold text-surface disabled:opacity-40"
              :disabled="drafts.length === 0 || diningStore.isSubmitting || hasActivePaymentIntent"
              @click="fire"
            >
            Simpan &amp; Kirim Dapur (Fire)
          </button>
        </section>

        <!-- Split bill -->
        <section class="rounded-2xl border border-custom-border p-4" data-testid="split-section">
          <div class="flex items-start justify-between gap-3">
            <div>
              <h3 class="text-sm font-bold">Pisah Bill</h3>
              <p class="mt-1 text-[11px] text-text-secondary">
                Pindahkan item fired utuh ke tagihan baru dalam grup meja yang sama.
              </p>
            </div>
            <button
              type="button"
              data-testid="split-mode-toggle"
              class="rounded-xl border border-custom-border px-3 py-1.5 text-[11px] font-semibold disabled:opacity-40"
              :disabled="diningStore.isSubmitting || hasActivePaymentIntent"
              @click="toggleSplitMode"
            >
              {{ splitMode ? 'Tutup Mode' : 'Pilih Item' }}
            </button>
          </div>

          <div v-if="splitMode" class="mt-3 space-y-2 rounded-xl bg-background/60 p-3">
            <p v-if="drafts.length > 0" data-testid="split-draft-warning" class="text-[11px] font-semibold text-warning">
              Kirim atau hapus draf item terlebih dahulu sebelum memisah bill.
            </p>
            <p v-else-if="firedItems.length === 0" class="text-[11px] text-text-secondary">
              Belum ada item fired yang dapat dipisah.
            </p>
            <p v-else class="text-[11px] text-text-secondary">
              Centang item fired yang ingin dipindahkan ke tagihan baru.
            </p>

            <div class="flex flex-wrap items-center justify-between gap-2">
              <span data-testid="split-selected-total" class="text-[11px] font-semibold tabular-nums">
                Total dipilih: {{ formatRupiah(selectedSplitTotal) }}
              </span>
              <button
                type="button"
                data-testid="split-bill-trigger"
                class="rounded-xl bg-primary px-3 py-1.5 text-[11px] font-bold text-surface disabled:opacity-40"
                :disabled="!canOpenSplitDialog"
                @click="openSplitDialog"
              >
                Pisah Bill ({{ selectedSplitItems.length }})
              </button>
            </div>

            <p v-if="splitWouldEmptySource" data-testid="split-empty-warning" class="text-[11px] font-semibold text-error">
              Tagihan sumber harus menyisakan minimal satu item fired.
            </p>
          </div>
        </section>

        <!-- Bagi Rata -->
        <section class="rounded-2xl border border-custom-border p-4" data-testid="equal-split-section">
          <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
              <h3 class="text-sm font-bold">Bagi Rata</h3>
              <p class="mt-1 text-[11px] text-text-secondary">
                Bagi total tagihan menjadi beberapa bagian nominal yang sama. Setiap bagian menjadi tagihan terbuka sendiri.
              </p>
            </div>
            <button
              type="button"
              data-testid="equal-split-open"
              class="rounded-xl border border-primary/40 px-3 py-1.5 text-[11px] font-bold text-primary disabled:opacity-40"
              :disabled="!canOpenEqualSplit"
              @click="openEqualSplitDialog"
            >
              Bagi Rata
            </button>
          </div>
          <p v-if="drafts.length > 0" class="mt-2 text-[10px] font-semibold text-warning">
            Kirim atau hapus draf item terlebih dahulu sebelum membagi rata.
          </p>
          <p v-else-if="firedItems.length === 0" class="mt-2 text-[10px] text-text-secondary">
            Belum ada item fired yang dapat dibagi rata.
          </p>
        </section>

        <!-- Fired rounds -->
        <section v-for="[round, items] in firedRounds" :key="round" class="rounded-2xl border border-custom-border p-4">
          <h3 class="mb-2 text-sm font-bold">Ronde {{ round }}</h3>
          <ul class="space-y-2 text-[11px]">
            <li v-for="item in items" :key="item.id" class="rounded-xl bg-background/60 p-3">
              <div class="flex flex-wrap items-center justify-between gap-2">
                <span class="font-semibold" :class="item.status === 'voided' ? 'line-through text-text-secondary' : ''">
                  {{ item.quantity }}× {{ item.product_name }} · {{ item.variant_name }}
                  <span v-if="item.origin_bill_number" class="ml-1 rounded-full bg-black/5 px-2 py-0.5 text-[9px]">dari {{ item.origin_bill_number }}</span>
                </span>
                <span class="tabular-nums">{{ formatRupiah(toMinorUnits(item.line_subtotal)) }}</span>
                <label
                  v-if="splitMode && item.status === 'fired'"
                  class="inline-flex items-center gap-1 text-[10px] font-semibold text-primary"
                >
                  <input
                    type="checkbox"
                    data-testid="split-item-checkbox"
                    :data-item-id="item.id"
                    :checked="selectedSplitIds.includes(item.id)"
                    :disabled="diningStore.isSubmitting"
                    @change="toggleSplitItem(item)"
                  />
                  Pisah
                </label>
                <div
                  v-if="splitMode && item.status === 'fired' && item.quantity > 1"
                  data-testid="split-qty-stepper"
                  class="inline-flex items-center gap-1 rounded-lg border border-custom-border bg-surface px-1.5 py-0.5 text-[10px]"
                >
                  <span class="text-text-secondary">Qty Split</span>
                  <button
                    type="button"
                    data-testid="split-qty-decrement"
                    aria-label="Kurangi qty split"
                    class="h-5 w-5 rounded border border-custom-border font-bold disabled:opacity-30"
                    :disabled="!selectedSplitIds.includes(item.id) || splitQtyFor(item) <= 1 || diningStore.isSubmitting"
                    @click="adjustSplitQty(item, -1)"
                  >
                    −
                  </button>
                  <span data-testid="split-qty-value" class="min-w-4 text-center font-bold tabular-nums">
                    {{ splitQtyFor(item) }}
                  </span>
                  <button
                    type="button"
                    data-testid="split-qty-increment"
                    aria-label="Tambah qty split"
                    class="h-5 w-5 rounded border border-custom-border font-bold disabled:opacity-30"
                    :disabled="!selectedSplitIds.includes(item.id) || splitQtyFor(item) >= item.quantity || diningStore.isSubmitting"
                    @click="adjustSplitQty(item, 1)"
                  >
                    +
                  </button>
                  <span class="text-text-secondary">/ {{ item.quantity }}</span>
                </div>
                <button
                  v-if="item.status === 'fired'"
                  type="button"
                  data-testid="void-item-trigger"
                  class="text-[10px] font-semibold text-error disabled:opacity-40"
                  :disabled="hasActivePaymentIntent"
                  @click="voidingItemId = item.id"
                >
                  Batalkan Item
                </button>
                <span v-else class="text-[10px] uppercase text-error">voided</span>
              </div>
              <p v-if="item.modifiers.length" class="text-[10px] text-text-secondary">+ {{ item.modifiers.map((modifier) => modifier.option_name).join(', ') }}</p>
              <p v-if="item.void_reason" class="text-[10px] italic text-text-secondary">Alasan void: {{ item.void_reason }}</p>

              <div v-if="voidingItemId === item.id" class="mt-2 space-y-2 rounded-lg bg-surface p-2">
                <input v-model="voidReason" placeholder="Alasan void (5–255)" class="w-full rounded-lg border border-custom-border px-2 py-1 text-[11px]" />
                <div class="flex gap-2">
                  <input v-model="approvalUsername" placeholder="Username supervisor" class="flex-1 rounded-lg border border-custom-border px-2 py-1 text-[11px]" />
                  <input v-model="approvalPin" type="password" maxlength="6" placeholder="PIN" class="w-24 rounded-lg border border-custom-border px-2 py-1 text-[11px]" />
                </div>
                <div class="flex gap-2">
                  <button type="button" data-testid="void-confirm" class="rounded-lg bg-error px-3 py-1 text-[10px] font-bold text-white disabled:opacity-40" :disabled="voidReason.trim().length < 5" @click="submitVoid">Konfirmasi Void</button>
                  <button type="button" class="rounded-lg border border-custom-border px-3 py-1 text-[10px]" @click="voidingItemId = null">Batal</button>
                </div>
              </div>
            </li>
          </ul>
        </section>

        </template>

        <!-- Operations -->
        <section class="grid gap-3 rounded-2xl border border-custom-border p-4" :class="isEqualSplitShare ? '' : 'md:grid-cols-2'">
          <div v-if="!isEqualSplitShare" class="space-y-2">
            <h3 class="text-xs font-bold">Pindah Meja</h3>
            <select v-model="targetTableId" class="w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-[11px]">
              <option :value="null">-- Hold / Takeaway --</option>
              <option v-for="table in availableTables" :key="table.id" :value="table.id">{{ table.name }}</option>
            </select>
            <div class="flex flex-wrap gap-2">
              <button
                type="button"
                data-testid="move-submit"
                class="rounded-xl border border-custom-border px-3 py-1.5 text-[11px] font-semibold disabled:opacity-40"
                :disabled="!canMoveTable || diningStore.isSubmitting"
                @click="move"
              >
                Pindahkan
              </button>
              <button
                v-if="canUseGroupMove"
                type="button"
                data-testid="move-group-submit"
                class="rounded-xl border border-primary/40 bg-primary/5 px-3 py-1.5 text-[11px] font-bold text-primary disabled:opacity-40"
                :disabled="!canMoveGroup"
                @click="moveGroup"
              >
                Pindah Grup
              </button>
            </div>
            <p v-if="!canMoveTable" data-testid="move-disabled-reason" class="text-[10px] font-semibold text-warning">
              {{ canUseGroupMove
                ? 'Grup memiliki lebih dari satu tagihan terbuka; gunakan Pindah Grup untuk memindahkan semua tagihan.'
                : 'Grup memiliki lebih dari satu tagihan terbuka; pindah meja dinonaktifkan.' }}
            </p>
          </div>

          <div v-if="isEqualSplitShare" class="space-y-2" data-testid="equal-split-move-group">
            <h3 class="text-xs font-bold">Pindah Grup</h3>
            <select v-model="targetTableId" data-testid="move-group-table" class="w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-[11px]">
              <option :value="null">-- Hold / Takeaway --</option>
              <option v-for="table in availableTables" :key="table.id" :value="table.id">{{ table.name }}</option>
            </select>
            <button
              type="button"
              data-testid="move-group-submit"
              class="rounded-xl border border-primary/40 bg-primary/5 px-3 py-1.5 text-[11px] font-bold text-primary disabled:opacity-40"
              :disabled="!canMoveGroup"
              @click="moveGroup"
            >
              Pindah Grup
            </button>
            <p class="text-[10px] text-text-secondary">Semua bagian yang masih terbuka dipindahkan bersama ke meja tujuan.</p>
          </div>

          <div v-if="!isEqualSplitShare" class="space-y-2">
            <h3 class="text-xs font-bold">Gabung Tagihan</h3>
            <select v-model="mergeSourceId" class="w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-[11px]">
              <option :value="null">-- Pilih bill sumber --</option>
              <option v-for="row in mergeCandidates" :key="row.id" :value="row.id">{{ row.bill_number }}</option>
            </select>
            <div class="flex gap-2">
              <input v-model="approvalUsername" placeholder="Supervisor (bila printed)" class="flex-1 rounded-lg border border-custom-border px-2 py-1 text-[11px]" />
              <input v-model="approvalPin" type="password" maxlength="6" placeholder="PIN" class="w-20 rounded-lg border border-custom-border px-2 py-1 text-[11px]" />
            </div>
            <button type="button" data-testid="merge-submit" class="rounded-xl border border-custom-border px-3 py-1.5 text-[11px] font-semibold disabled:opacity-40" :disabled="drafts.length > 0 || hasActivePaymentIntent || diningStore.isSubmitting" @click="merge">Gabungkan</button>
          </div>
        </section>
      </div>

      <footer class="flex flex-wrap gap-2 border-t border-custom-border p-4">
        <button type="button" data-testid="print-proforma" class="rounded-xl border border-custom-border px-3 py-2 text-[11px] font-semibold disabled:opacity-40" :disabled="drafts.length > 0 || diningStore.isSubmitting || hasActivePaymentIntent" @click="proforma">
          Cetak Bill Sementara
          <span v-if="bill.proforma.needs_reprint" class="ml-1 rounded-full bg-warning/10 px-2 py-0.5 text-[9px] text-warning">Perlu Cetak Ulang</span>
        </button>
        <button type="button" data-testid="cancel-bill-trigger" class="rounded-xl border border-error/30 px-3 py-2 text-[11px] font-semibold text-error disabled:opacity-40" :disabled="hasActivePaymentIntent" @click="cancelling = !cancelling">
          Batal Bill
        </button>
        <button type="button" data-testid="settle-submit" class="ml-auto rounded-xl bg-primary px-5 py-2 text-xs font-bold text-surface disabled:opacity-40" :disabled="drafts.length > 0 || diningStore.isSubmitting || hasActivePaymentIntent" @click="emit('settle', bill.id)">
          Bayar / Settle
        </button>

        <div v-if="cancelling" class="flex w-full flex-wrap items-center gap-2 rounded-xl bg-error/5 p-3">
          <span class="text-[11px] text-error">
            {{ isEqualSplitShare
              ? 'Pembatalan bagian akan membatalkan semua bagian yang belum dibayar (wajib alasan dan PIN).'
              : 'Pembatalan bill wajib alasan (dan PIN bila sudah fired/printed).' }}
          </span>
          <input v-model="approvalUsername" placeholder="Username supervisor" class="rounded-lg border border-custom-border px-2 py-1 text-[11px]" />
          <input v-model="approvalPin" type="password" maxlength="6" placeholder="PIN" class="w-20 rounded-lg border border-custom-border px-2 py-1 text-[11px]" />
          <button type="button" class="rounded-lg bg-error px-3 py-1 text-[10px] font-bold text-white" @click="cancel">Konfirmasi Batal</button>
        </div>
      </footer>
    </aside>

    <div
      v-if="showSplitDialog"
      data-testid="split-dialog"
      class="fixed inset-0 z-[170] flex items-center justify-center bg-black/50 p-4"
      @click.self="closeSplitDialog"
    >
      <div class="w-full max-w-md space-y-3 rounded-2xl bg-surface p-5 shadow-2xl">
        <div>
          <h3 class="text-sm font-bold">Pisah Bill · {{ bill.bill_number }}</h3>
          <p class="text-[11px] text-text-secondary">
            Item terpilih dipindahkan ke tagihan baru dalam grup meja yang sama.
          </p>
        </div>

        <ul data-testid="split-selected-items" class="max-h-40 space-y-1 overflow-y-auto rounded-xl bg-background/60 p-3 text-[11px]">
          <li v-for="item in selectedSplitItems" :key="item.id" class="flex justify-between gap-2">
            <span>{{ splitQtyFor(item) }}× {{ item.product_name }} · {{ item.variant_name }}<span v-if="item.quantity > 1" class="text-text-secondary"> (dari {{ item.quantity }})</span></span>
            <span class="tabular-nums">{{ formatRupiah(partialLineSubtotal(item, splitQtyFor(item))) }}</span>
          </li>
        </ul>

        <p data-testid="split-dialog-total" class="text-right text-[11px] font-semibold tabular-nums">
          Total dipilih: {{ formatRupiah(selectedSplitTotal) }}
        </p>

        <label class="block text-[11px] font-semibold">
          Alasan split
          <input
            v-model="splitReason"
            data-testid="split-reason"
            type="text"
            maxlength="255"
            :placeholder="printedBill ? 'Alasan split (wajib 5–255)' : 'Alasan split (opsional)'"
            class="mt-1 w-full rounded-xl border border-custom-border px-3 py-2 text-xs"
          />
        </label>

        <template v-if="printedBill">
          <p class="text-[10px] text-text-secondary">
            Bill sudah dicetak: alasan wajib 5–255 karakter. Persetujuan supervisor wajib untuk kasir.
          </p>
          <div class="grid grid-cols-2 gap-2">
            <input
              v-model="approvalUsername"
              data-testid="split-approval-username"
              placeholder="Username supervisor"
              class="rounded-lg border border-custom-border px-2 py-1 text-[11px]"
            />
            <input
              v-model="approvalPin"
              data-testid="split-approval-pin"
              type="password"
              maxlength="6"
              placeholder="PIN"
              class="rounded-lg border border-custom-border px-2 py-1 text-[11px]"
            />
          </div>
        </template>

        <p
          v-if="diningStore.error"
          data-testid="split-dialog-error"
          class="rounded-xl border border-error/30 bg-error/5 p-2 text-[11px] font-semibold text-error"
        >
          {{ diningStore.error.message }}
        </p>

        <div class="flex gap-2">
          <button
            type="button"
            data-testid="split-confirm"
            class="flex-1 rounded-xl bg-primary px-3 py-2 text-xs font-bold text-surface disabled:opacity-40"
            :disabled="!canConfirmSplit || diningStore.isSubmitting"
            @click="confirmSplit"
          >
            Pisahkan Tagihan
          </button>
          <button
            type="button"
            data-testid="split-cancel"
            class="rounded-xl border border-custom-border px-3 py-2 text-xs font-semibold disabled:opacity-40"
            :disabled="diningStore.isSubmitting"
            @click="closeSplitDialog"
          >
            Batal
          </button>
        </div>
      </div>
    </div>

    <div
      v-if="showEqualSplitDialog"
      data-testid="equal-split-dialog"
      class="fixed inset-0 z-[175] flex items-center justify-center bg-black/50 p-4"
      @click.self="closeEqualSplitDialog"
    >
      <div class="w-full max-w-md space-y-3 rounded-2xl bg-surface p-5 shadow-2xl">
        <div class="flex items-start justify-between gap-2">
          <div>
            <h3 class="text-sm font-bold">Bagi Rata · {{ bill.bill_number }}</h3>
            <p class="text-[11px] text-text-secondary">
              Total tagihan dibagi menjadi nominal rupiah penuh. Bagian terakhir menampung selisih Rp1.
            </p>
          </div>
          <button type="button" class="rounded-lg border border-custom-border px-2 py-1 text-[10px] font-semibold" @click="closeEqualSplitDialog">Tutup</button>
        </div>

        <label class="block text-[11px] font-semibold">
          Jumlah bagian (2–20)
          <input
            v-model.number="equalParts"
            data-testid="equal-split-parts"
            type="number"
            min="2"
            max="20"
            step="1"
            class="mt-1 w-full rounded-xl border border-custom-border px-3 py-2 text-xs"
          />
        </label>
        <p v-if="!equalPartsValid" data-testid="equal-split-parts-error" class="text-[10px] font-semibold text-error">
          Jumlah bagian harus bilangan bulat 2 sampai 20.
        </p>

        <div class="rounded-xl bg-background/60 p-3">
          <div class="flex items-center justify-between gap-2 text-[11px] font-semibold">
            <span>Pratinjau pembagian</span>
            <span v-if="equalQuoteReady" data-testid="equal-split-total" class="tabular-nums">
              Total: {{ money(diningStore.quote?.grand_total) }}
            </span>
          </div>
          <p v-if="diningStore.isQuoting" class="mt-2 text-[11px] text-text-secondary">Menghitung total tagihan…</p>
          <p v-else-if="!equalQuoteReady" class="mt-2 text-[11px] text-error">Total tagihan belum dapat dimuat.</p>
          <ul v-else data-testid="equal-split-preview" class="mt-2 max-h-40 space-y-1 overflow-y-auto text-[11px]">
            <li
              v-for="(amount, index) in equalPreviewTotals"
              :key="index"
              data-testid="equal-split-preview-share"
              class="flex justify-between gap-2 rounded-lg bg-surface px-2 py-1"
            >
              <span>Bagian {{ index + 1 }} / {{ equalParts }}</span>
              <span class="tabular-nums font-semibold">{{ money(amount) }}</span>
            </li>
          </ul>
        </div>

        <label class="block text-[11px] font-semibold">
          Alasan bagi rata
          <input
            v-model="equalReason"
            data-testid="equal-split-reason"
            type="text"
            maxlength="255"
            :placeholder="printedBill ? 'Alasan bagi rata (wajib 5–255)' : 'Alasan bagi rata (opsional)'"
            class="mt-1 w-full rounded-xl border border-custom-border px-3 py-2 text-xs"
          />
        </label>

        <template v-if="printedBill">
          <p class="text-[10px] text-text-secondary">
            Bill sudah dicetak: alasan wajib 5–255 karakter. Persetujuan supervisor wajib untuk kasir.
          </p>
          <div class="grid grid-cols-2 gap-2">
            <input
              v-model="equalApprovalUsername"
              data-testid="equal-split-approval-username"
              placeholder="Username supervisor"
              class="rounded-lg border border-custom-border px-2 py-1 text-[11px]"
            />
            <input
              v-model="equalApprovalPin"
              data-testid="equal-split-approval-pin"
              type="password"
              maxlength="6"
              placeholder="PIN"
              class="rounded-lg border border-custom-border px-2 py-1 text-[11px]"
            />
          </div>
        </template>

        <p
          v-if="diningStore.error"
          data-testid="equal-split-error"
          class="rounded-xl border border-error/30 bg-error/5 p-2 text-[11px] font-semibold text-error"
        >
          {{ diningStore.error.message }}
        </p>

        <div class="flex gap-2">
          <button
            type="button"
            data-testid="equal-split-confirm"
            class="flex-1 rounded-xl bg-primary px-3 py-2 text-xs font-bold text-surface disabled:opacity-40"
            :disabled="!canConfirmEqualSplit || diningStore.isSubmitting"
            @click="confirmEqualSplit"
          >
            Bagi Rata Sekarang
          </button>
          <button
            type="button"
            data-testid="equal-split-cancel"
            class="rounded-xl border border-custom-border px-3 py-2 text-xs font-semibold disabled:opacity-40"
            :disabled="diningStore.isSubmitting"
            @click="closeEqualSplitDialog"
          >
            Batal
          </button>
        </div>
      </div>
    </div>
  </div>
</template>
