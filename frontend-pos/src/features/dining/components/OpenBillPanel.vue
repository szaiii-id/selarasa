<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useDiningStore } from '@/features/dining/stores/diningStore';
import { useCatalogStore } from '@/features/cashier/stores/catalogStore';
import { formatRupiah, toMinorUnits } from '@shared/utils/money';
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

const bill = computed(() => diningStore.activeBill ?? props.bill);

const drafts = computed(() => bill.value?.items.filter((item) => item.status === 'draft') ?? []);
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
const mergeCandidates = computed(() => props.bills.filter((row) => row.id !== bill.value?.id));

const approval = computed(() =>
  approvalUsername.value.trim() !== '' && approvalPin.value.length === 6
    ? { username: approvalUsername.value.trim(), pin: approvalPin.value }
    : undefined,
);

onMounted(async () => {
  catalogStore.activeChannelId = bill.value?.channel.id ?? null;
  await catalogStore.loadProducts({ channel_id: bill.value?.channel.id ?? undefined });
});

const pickVariant = (variantId: number): void => {
  const pair = variants.value.find((row) => row.variant.id === variantId);

  if (pair && pair.variant.modifier_groups.length > 0) {
    selectedVariantId.value = variantId;
    selectedOptions.value = Object.fromEntries(pair.variant.modifier_groups.map((group) => [group.id, []]));
    return;
  }

  void diningStore.addItem(variantId);
};

const confirmOptions = async (): Promise<void> => {
  if (selectedVariantId.value === null) return;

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
  if (await diningStore.fire() && diningStore.lastKot) {
    emit('kot', diningStore.lastKot);
  }
};

const submitVoid = async (): Promise<void> => {
  if (voidingItemId.value === null) return;

  if (await diningStore.voidItem(voidingItemId.value, voidReason.value.trim(), approval.value)) {
    voidingItemId.value = null;
    voidReason.value = '';
    approvalUsername.value = '';
    approvalPin.value = '';
  }
};

const move = async (): Promise<void> => {
  if (await diningStore.moveTable(targetTableId.value)) {
    targetTableId.value = null;
  }
};

const merge = async (): Promise<void> => {
  if (mergeSourceId.value === null) return;
  await diningStore.mergeInto(mergeSourceId.value, approval.value);
};

const cancel = async (): Promise<void> => {
  if (await diningStore.cancelBill('Dibatalkan oleh kasir', approval.value)) {
    cancelling.value = false;
    emit('close');
  }
};

const proforma = async (): Promise<void> => {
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
          <h2 class="text-sm font-bold">Open Bill · {{ bill.bill_number }}</h2>
          <p class="text-[11px] text-text-secondary">
            {{ bill.dining_table?.name ?? 'Hold / Takeaway' }} · {{ bill.channel.name }} · v{{ bill.version }}
          </p>
        </div>
        <button type="button" class="rounded-xl border border-custom-border px-3 py-1.5 text-[11px] font-semibold" @click="emit('close')">
          Tutup
        </button>
      </header>

      <div class="flex-1 overflow-y-auto p-5 space-y-5">
        <p v-if="diningStore.error" data-testid="dining-error" class="rounded-xl border border-error/30 bg-error/5 p-3 text-[11px] font-semibold text-error">
          {{ diningStore.error.message }}
        </p>

        <!-- Draft section -->
        <section class="rounded-2xl border border-custom-border p-4">
          <div class="flex items-center justify-between">
            <h3 class="text-sm font-bold">Draf (belum dikirim)</h3>
            <button type="button" class="rounded-xl border border-custom-border px-3 py-1.5 text-[11px] font-semibold" @click="showCatalog = !showCatalog">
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
                <button type="button" class="h-6 w-6 rounded border border-custom-border" @click="diningStore.updateItemQuantity(item.id, item.quantity - 1)">−</button>
                <span class="tabular-nums">{{ item.quantity }}</span>
                <button type="button" class="h-6 w-6 rounded border border-custom-border" @click="diningStore.updateItemQuantity(item.id, item.quantity + 1)">+</button>
                <button type="button" class="text-[10px] font-semibold text-error" @click="diningStore.removeItem(item.id)">Hapus</button>
              </span>
              <span class="w-full text-right tabular-nums text-text-secondary">{{ formatRupiah(toMinorUnits(item.line_subtotal)) }}</span>
            </li>
          </ul>

          <button
            type="button"
            data-testid="fire-submit"
            class="mt-3 w-full rounded-xl bg-primary px-4 py-2.5 text-xs font-bold text-surface disabled:opacity-40"
            :disabled="drafts.length === 0 || diningStore.isSubmitting"
            @click="fire"
          >
            Simpan &amp; Kirim Dapur (Fire)
          </button>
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
                <button
                  v-if="item.status === 'fired'"
                  type="button"
                  data-testid="void-item-trigger"
                  class="text-[10px] font-semibold text-error"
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

        <!-- Operations -->
        <section class="grid gap-3 rounded-2xl border border-custom-border p-4 md:grid-cols-2">
          <div class="space-y-2">
            <h3 class="text-xs font-bold">Pindah Meja</h3>
            <select v-model="targetTableId" class="w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-[11px]">
              <option :value="null">-- Hold / Takeaway --</option>
              <option v-for="table in availableTables" :key="table.id" :value="table.id">{{ table.name }}</option>
            </select>
            <button type="button" data-testid="move-submit" class="rounded-xl border border-custom-border px-3 py-1.5 text-[11px] font-semibold" @click="move">Pindahkan</button>
          </div>

          <div class="space-y-2">
            <h3 class="text-xs font-bold">Gabung Tagihan</h3>
            <select v-model="mergeSourceId" class="w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-[11px]">
              <option :value="null">-- Pilih bill sumber --</option>
              <option v-for="row in mergeCandidates" :key="row.id" :value="row.id">{{ row.bill_number }}</option>
            </select>
            <div class="flex gap-2">
              <input v-model="approvalUsername" placeholder="Supervisor (bila printed)" class="flex-1 rounded-lg border border-custom-border px-2 py-1 text-[11px]" />
              <input v-model="approvalPin" type="password" maxlength="6" placeholder="PIN" class="w-20 rounded-lg border border-custom-border px-2 py-1 text-[11px]" />
            </div>
            <button type="button" data-testid="merge-submit" class="rounded-xl border border-custom-border px-3 py-1.5 text-[11px] font-semibold" :disabled="drafts.length > 0" @click="merge">Gabungkan</button>
          </div>
        </section>
      </div>

      <footer class="flex flex-wrap gap-2 border-t border-custom-border p-4">
        <button type="button" data-testid="print-proforma" class="rounded-xl border border-custom-border px-3 py-2 text-[11px] font-semibold" :disabled="drafts.length > 0 || diningStore.isSubmitting" @click="proforma">
          Cetak Bill Sementara
          <span v-if="bill.proforma.needs_reprint" class="ml-1 rounded-full bg-warning/10 px-2 py-0.5 text-[9px] text-warning">Perlu Cetak Ulang</span>
        </button>
        <button type="button" data-testid="cancel-bill-trigger" class="rounded-xl border border-error/30 px-3 py-2 text-[11px] font-semibold text-error" @click="cancelling = !cancelling">
          Batal Bill
        </button>
        <button type="button" data-testid="settle-submit" class="ml-auto rounded-xl bg-primary px-5 py-2 text-xs font-bold text-surface disabled:opacity-40" :disabled="drafts.length > 0 || diningStore.isSubmitting" @click="emit('settle', bill.id)">
          Bayar / Settle
        </button>

        <div v-if="cancelling" class="flex w-full flex-wrap items-center gap-2 rounded-xl bg-error/5 p-3">
          <span class="text-[11px] text-error">Pembatalan bill wajib alasan (dan PIN bila sudah fired/printed).</span>
          <input v-model="approvalUsername" placeholder="Username supervisor" class="rounded-lg border border-custom-border px-2 py-1 text-[11px]" />
          <input v-model="approvalPin" type="password" maxlength="6" placeholder="PIN" class="w-20 rounded-lg border border-custom-border px-2 py-1 text-[11px]" />
          <button type="button" class="rounded-lg bg-error px-3 py-1 text-[10px] font-bold text-white" @click="cancel">Konfirmasi Batal</button>
        </div>
      </footer>
    </aside>
  </div>
</template>
