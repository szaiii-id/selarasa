<script setup lang="ts">
defineOptions({ name: 'CashierHome' });
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useAuthStore } from '@/shared/stores/authStore';
import { useShiftStore } from '@/features/shift/stores/shiftStore';
import { useCatalogStore } from '@/features/cashier/stores/catalogStore';
import { useCartStore } from '@/features/cashier/stores/cartStore';
import { useOrderStore } from '@/features/order/stores/orderStore';
import CheckoutDrawer from '@/features/order/components/CheckoutDrawer.vue';
import CashDrawerDrawer from '@/features/shift/components/CashDrawerDrawer.vue';
import XReportModal from '@/features/shift/components/XReportModal.vue';
import OrderHistoryPanel from '@/features/order/components/OrderHistoryPanel.vue';
import OrderReceipt from '@/features/order/components/OrderReceipt.vue';
import PartiallyPaidRecoveryModal from '@/features/order/components/PartiallyPaidRecoveryModal.vue';
import OrderRefundModal from '@/features/order/components/OrderRefundModal.vue';
import AlertBanner from '@/shared/components/common/AlertBanner.vue';
import { useNoticeQueue } from '@/features/cashier/composables/useNoticeQueue';
import { usePrintService } from '@/features/printing/services/printService';
import { useOfflineStore } from '@/features/offline/stores/offlineStore';
import OfflineReceipt from '@/features/offline/components/OfflineReceipt.vue';
import type { OfflineOutboxOrder } from '@/features/offline/types';
import { formatRupiah, toMinorUnits } from '@shared/utils/money';
import type { PosOrder } from '@shared/types/order';
import type {
  PosCatalogProduct,
  PosCatalogVariant,
  PosModifierGroup,
  PosModifierOption,
} from '@shared/types/posCatalog';

const router = useRouter();
const authStore = useAuthStore();
const shiftStore = useShiftStore();
const catalogStore = useCatalogStore();
const cartStore = useCartStore();
const orderStore = useOrderStore();
const offlineStore = useOfflineStore();
const { activeNotice, showNotice, dismissNotice } = useNoticeQueue();
const printService = usePrintService();

// Template helper: money string -> BigInt minor units.
const toMinor = toMinorUnits;

const search = ref('');
const categoryId = ref<number | null>(null);

const pendingChannelId = ref<number | null>(null);
const selected = ref<{ product: PosCatalogProduct; variant: PosCatalogVariant } | null>(null);
const selectedOptions = ref<Record<number, number[]>>({});

const canRefundOrder = computed(() => ['admin', 'manager'].includes(authStore.user?.role ?? ''));

const isLocked = computed(
  () => shiftStore.shiftStatus === 'overtime' && shiftStore.hasUsedGracePeriod,
);

const variantCards = computed(() =>
  catalogStore.products.flatMap((product) =>
    product.variants.map((variant) => ({ product, variant })),
  ),
);

const pendingChannel = computed(
  () => catalogStore.channels.find((channel) => channel.id === pendingChannelId.value) ?? null,
);

const filters = () => ({
  channel_id: catalogStore.activeChannelId ?? undefined,
  category_id: categoryId.value ?? undefined,
  search: search.value.trim() || undefined,
});

const reload = async (force = false): Promise<void> => {
  await catalogStore.loadProducts(filters(), force);
};

onMounted(async () => {
  await catalogStore.loadChannels();
  await catalogStore.loadCategories();
  await reload();
  void orderStore.loadPartiallyPaid();
});

const applyChannel = async (channelId: number): Promise<void> => {
  catalogStore.activeChannelId = channelId;
  offlineStore.rememberActiveChannel(channelId);
  pendingChannelId.value = null;
  await catalogStore.loadCategories();
  await reload();
};

const requestChannel = async (channelId: number): Promise<void> => {
  if (channelId === catalogStore.activeChannelId) return;

  // No silent reprice: with a filled cart the switch needs an explicit choice.
  if (cartStore.lines.length > 0) {
    pendingChannelId.value = channelId;
    return;
  }

  await applyChannel(channelId);
};

const stayOnChannel = (): void => {
  pendingChannelId.value = null;
};

const switchAndClear = async (): Promise<void> => {
  const channelId = pendingChannelId.value;
  cartStore.clear();

  if (channelId !== null) await applyChannel(channelId);
};

const applyCategory = async (id: number | null): Promise<void> => {
  categoryId.value = id;
  await reload();
};

const refresh = async (): Promise<void> => {
  catalogStore.clear();
  await reload(true);
};

const loadMore = async (): Promise<void> => {
  await catalogStore.appendPage({ ...filters(), page: (catalogStore.meta?.current_page ?? 1) + 1 });
};

const openVariant = (product: PosCatalogProduct, variant: PosCatalogVariant): void => {
  if (isLocked.value || variant.status !== 'available' || !variant.is_orderable) return;

  if (variant.modifier_groups.length === 0) {
    cartStore.add(product, variant);
    return;
  }

  selected.value = { product, variant };
  selectedOptions.value = Object.fromEntries(
    variant.modifier_groups.map((group) => [group.id, [] as number[]]),
  );
};

const toggleOption = (group: PosModifierGroup, option: PosModifierOption): void => {
  if (option.status !== 'available') return;

  const current = selectedOptions.value[group.id] ?? [];

  if (group.selection_type === 'single') {
    selectedOptions.value[group.id] = current.includes(option.id) ? [] : [option.id];
    return;
  }

  if (current.includes(option.id)) {
    selectedOptions.value[group.id] = current.filter((id) => id !== option.id);
    return;
  }

  if (current.length >= group.effective_max_select) return;

  selectedOptions.value[group.id] = [...current, option.id];
};

const selectionValid = computed(
  () =>
    selected.value?.variant.modifier_groups.every(
      (group) => (selectedOptions.value[group.id]?.length ?? 0) >= group.effective_min_select,
    ) ?? false,
);

const confirmVariant = (): void => {
  if (selected.value === null || !selectionValid.value) return;

  const { product, variant } = selected.value;
  const options = variant.modifier_groups.flatMap((group) =>
    group.options.filter((option) => selectedOptions.value[group.id]?.includes(option.id)),
  );

  cartStore.add(product, variant, options, variant.modifier_groups);
  selected.value = null;
};

// ==========================================
// ORDER FLOW (quote -> checkout -> receipt)
// ==========================================
const isCheckoutOpen = ref(false);
const isCashDrawerOpen = ref(false);
const isXReportOpen = ref(false);
const isHistoryOpen = ref(false);
const isReceiptOpen = ref(false);
const receiptOrder = ref<PosOrder | null>(null);
const isPartialOpen = ref(false);
const isRefundOpen = ref(false);
const refundOrder = ref<PosOrder | null>(null);
const isOfflineReceiptOpen = ref(false);
const offlineReceiptOrder = ref<OfflineOutboxOrder | null>(null);

const openCheckout = (): void => {
  if (cartStore.lines.length === 0 || isLocked.value) return;
  isCheckoutOpen.value = true;
};

const handleOfflinePaid = (order: OfflineOutboxOrder): void => {
  isCheckoutOpen.value = false;
  cartStore.clear();
  offlineReceiptOrder.value = order;
  isOfflineReceiptOpen.value = true;
  showNotice(`Transaksi offline ${order.offline_ref_number} tersimpan dan menunggu sinkronisasi.`, 'success');
};

const handlePaid = (order: PosOrder): void => {
  isCheckoutOpen.value = false;
  cartStore.clear();
  receiptOrder.value = order;
  isReceiptOpen.value = true;

  if (order.id) {
    void printService.printDocument({ document_type: 'receipt', order_id: order.id });
  }

  if (shiftStore.shiftStatus === 'overtime' || shiftStore.isFinishingOvertimeTransaction) {
    shiftStore.isFinishingOvertimeTransaction = false;
    shiftStore.hasUsedGracePeriod = true;
  }

  void reload(true);
};

const openDrawerForCashLeg = (): void => {
  void printService.openDrawer({ reason: 'Pembayaran tunai multi-tender' });
};

const handlePartialOpened = (): void => {
  isCheckoutOpen.value = false;
  cartStore.clear();

  if (orderStore.lastOpenDrawer) openDrawerForCashLeg();

  void orderStore.loadPartiallyPaid();
  isPartialOpen.value = true;
};

const handlePartialCompleted = (order: PosOrder): void => {
  isPartialOpen.value = false;
  handlePaid(order);
};

const openRefund = (order: PosOrder): void => {
  refundOrder.value = order;
  isRefundOpen.value = true;
};

const handleRefunded = (): void => {
  isRefundOpen.value = false;
  refundOrder.value = null;
  showNotice('Refund berhasil diproses.', 'success');
  void orderStore.loadPartiallyPaid();
};

const handleCatalogChanged = (): void => {
  // Keep the cart: the cashier has to review it against the fresh catalog.
  catalogStore.clear();
  void reload(true);
};

const handleShiftEnded = (code: 'no_open_shift' | 'shift_not_open'): void => {
  isCheckoutOpen.value = false;
  isHistoryOpen.value = false;
  catalogStore.clear();
  cartStore.clear();
  shiftStore.currentShift = null;

  showNotice(
    code === 'no_open_shift'
      ? 'No open shift. Please open a shift first.'
      : 'Your shift is no longer open. Please return to the shift screen.',
    'error',
  );

  void router.push({ name: 'OpenShift' });
};

const handleGraceExhausted = (): void => {
  // Lets the topbar watcher open the End Shift modal.
  shiftStore.hasUsedGracePeriod = true;
  showNotice(
    'Shift time has ended and the final grace transaction was already used. Please end your shift.',
    'error',
  );
};

const openHistoryOrder = async (orderId: number): Promise<void> => {
  const order = await orderStore.loadOrder(orderId);

  if (order === null) {
    const code = orderStore.error?.code;

    if (code === 'no_open_shift' || code === 'shift_not_open') {
      handleShiftEnded(code);
    } else if (orderStore.error) {
      showNotice(orderStore.error.message, 'error');
    }

    return;
  }

  isHistoryOpen.value = false;
  receiptOrder.value = order;
  isReceiptOpen.value = true;
};
</script>

<template>
  <div class="h-full flex flex-col lg:flex-row gap-6 animate-fade-in absolute inset-0 pb-6 pr-4 lg:pr-6">
    <!-- ========================================== -->
    <!-- CATALOG                                     -->
    <!-- ========================================== -->
    <section class="flex-1 min-w-0 rounded-2xl bg-surface shadow-sm flex flex-col overflow-hidden">
      <!-- Notices & banners -->
      <div v-if="activeNotice" class="mx-5 mt-5 shrink-0">
        <AlertBanner
          :message="activeNotice.message"
          :type="activeNotice.type"
          dismissible
          @dismiss="dismissNotice"
        />
      </div>

      <div
        v-if="shiftStore.shiftStatus === 'overtime'"
        class="mx-5 mt-5 p-4 bg-error/10 border border-error/20 text-error rounded-xl shadow-sm shrink-0"
      >
        <h3 class="font-bold text-error">Shift Time Ended!</h3>
        <p class="text-sm mt-1">
          Your shift time has ended. Perform <strong>End Shift</strong> immediately from the top menu
          to balance the cash drawer.
        </p>
      </div>

      <!-- Toolbar -->
      <div class="p-5 flex flex-wrap items-end gap-3 border-b border-white/40">
        <div>
          <label for="pos-channel" class="text-[11px] font-semibold">Channel</label>
          <select
            id="pos-channel"
            :value="catalogStore.activeChannelId ?? undefined"
            class="mt-1 rounded-xl border border-custom-border bg-white/60 px-3 py-2 text-xs"
            @change="requestChannel(Number(($event.target as HTMLSelectElement).value))"
          >
            <option v-for="channel in catalogStore.channels" :key="channel.id" :value="channel.id">
              {{ channel.name }}
            </option>
          </select>
        </div>

        <div class="flex-1 min-w-40">
          <label for="pos-search" class="text-[11px] font-semibold">Search</label>
          <input
            id="pos-search"
            v-model="search"
            type="search"
            placeholder="Product, variant or SKU"
            class="mt-1 w-full rounded-xl border border-custom-border bg-white/60 px-3 py-2 text-xs"
            @keyup.enter="reload()"
          />
        </div>

        <button
          type="button"
          class="rounded-xl border border-custom-border px-4 py-2 text-xs font-semibold hover:bg-white/60"
          @click="refresh"
        >
          Refresh
        </button>

        <button
          v-if="shiftStore.currentShift"
          type="button"
          data-testid="open-tables-btn"
          class="rounded-xl border border-custom-border px-4 py-2 text-xs font-semibold hover:bg-white/60 disabled:opacity-40"
          :disabled="offlineStore.isOffline"
          :title="offlineStore.isOffline ? 'Open Bill membutuhkan koneksi internet' : undefined"
          @click="router.push({ name: 'Tables' })"
        >
          Meja / Open Bill
        </button>

        <button
          type="button"
          data-testid="open-kds-btn"
          class="rounded-xl border border-custom-border px-4 py-2 text-xs font-semibold hover:bg-white/60 disabled:opacity-40"
          :disabled="offlineStore.isOffline"
          :title="offlineStore.isOffline ? 'KDS membutuhkan koneksi internet' : undefined"
          @click="router.push({ name: 'Kds' })"
        >
          Layar Dapur
        </button>

        <button
          v-if="shiftStore.currentShift"
          type="button"
          class="rounded-xl border border-custom-border px-4 py-2 text-xs font-semibold hover:bg-white/60"
          @click="isCashDrawerOpen = true"
        >
          Arus Kas
        </button>

        <button
          v-if="shiftStore.currentShift"
          type="button"
          class="rounded-xl border border-custom-border px-4 py-2 text-xs font-semibold hover:bg-white/60"
          @click="isXReportOpen = true"
        >
          X-Report
        </button>

        <button
          v-if="orderStore.partiallyPaidOrders.length > 0"
          type="button"
          data-testid="partially-paid-banner"
          class="rounded-xl border border-warning/40 bg-warning/10 px-4 py-2 text-xs font-bold text-warning hover:bg-warning/20"
          @click="isPartialOpen = true"
        >
          Sesi Pembayaran Tertunda ({{ orderStore.partiallyPaidOrders.length }})
        </button>

        <p v-if="catalogStore.lastUpdatedAt" class="text-[10px] text-text-secondary w-full">
          Last updated: {{ new Date(catalogStore.lastUpdatedAt).toLocaleTimeString() }}
        </p>
      </div>

      <!-- Categories -->
      <div class="px-5 pt-4 flex flex-wrap gap-2">
        <button
          type="button"
          class="rounded-full px-3 py-1 text-[11px] font-semibold border"
          :class="categoryId === null ? 'border-primary bg-primary/10 text-primary' : 'border-custom-border text-text-secondary'"
          @click="applyCategory(null)"
        >
          All
        </button>
        <button
          v-for="category in catalogStore.categories"
          :key="category.id"
          type="button"
          class="rounded-full px-3 py-1 text-[11px] font-semibold border"
          :class="categoryId === category.id ? 'border-primary bg-primary/10 text-primary' : 'border-custom-border text-text-secondary'"
          @click="applyCategory(category.id)"
        >
          {{ category.name }}
        </button>
      </div>

      <!-- Error -->
      <div v-if="catalogStore.errorMessage" role="alert" class="m-5 rounded-xl border border-error/30 bg-error/5 p-3 text-xs text-error">
        {{ catalogStore.errorMessage }}
        <button type="button" class="ml-2 underline font-semibold" @click="reload(true)">Try again</button>
      </div>

      <!-- Grid -->
      <div v-else class="flex-1 overflow-y-auto p-5">
        <div v-if="catalogStore.isLoading && variantCards.length === 0" class="py-16 text-center text-sm text-text-secondary">
          Loading catalog...
        </div>

        <div v-else-if="variantCards.length === 0" class="py-16 text-center">
          <p class="text-sm font-semibold">No items on this channel</p>
          <p class="text-xs text-text-secondary mt-1">Try another channel or category.</p>
        </div>

        <div v-else class="grid grid-cols-2 md:grid-cols-3 xl:grid-cols-4 gap-3">
          <button
            v-for="card in variantCards"
            :key="card.variant.id"
            type="button"
            class="text-left rounded-xl border border-custom-border bg-white/60 p-3 transition hover:border-primary/50 disabled:opacity-50 disabled:cursor-not-allowed"
            :disabled="isLocked || card.variant.status !== 'available' || !card.variant.is_orderable"
            @click="openVariant(card.product, card.variant)"
          >
            <p class="text-xs font-bold truncate">{{ card.product.name }}</p>
            <p class="text-[10px] text-text-secondary truncate">{{ card.variant.name }} · {{ card.variant.sku }}</p>
            <p class="text-sm font-bold text-primary mt-2 tabular-nums">{{ formatRupiah(toMinor(card.variant.price)) }}</p>
            <span
              v-if="card.variant.status === 'outlet_sold_out'"
              class="inline-block mt-1 rounded-full bg-black/5 px-2 py-0.5 text-[10px] font-bold uppercase text-text-secondary"
            >
              Sold out
            </span>
            <span
              v-else-if="!card.variant.is_orderable"
              class="inline-block mt-1 rounded-full bg-warning/10 px-2 py-0.5 text-[10px] font-bold uppercase text-warning"
            >
              Modifier unavailable
            </span>
          </button>
        </div>

        <div v-if="catalogStore.hasMore" class="mt-5 text-center">
          <button
            type="button"
            class="rounded-xl border border-custom-border px-4 py-2 text-xs font-semibold hover:bg-white/60 disabled:opacity-40"
            :disabled="catalogStore.isLoading"
            @click="loadMore"
          >
            Load more
          </button>
        </div>
      </div>
    </section>

    <!-- ========================================== -->
    <!-- CART                                        -->
    <!-- ========================================== -->
    <aside class="lg:w-80 shrink-0 rounded-2xl bg-surface shadow-sm flex flex-col overflow-hidden">
      <div class="p-5 border-b border-white/40 flex items-center justify-between">
        <h2 class="text-sm font-bold">Cart ({{ cartStore.itemCount }})</h2>
        <div class="flex items-center gap-3">
          <button
            type="button"
            class="text-[11px] font-semibold text-text-secondary hover:text-primary"
            @click="isHistoryOpen = true"
          >
            History
          </button>
          <button
            type="button"
            class="text-[11px] font-semibold text-text-secondary hover:text-error disabled:opacity-40"
            :disabled="cartStore.lines.length === 0"
            @click="cartStore.clear()"
          >
            Empty
          </button>
        </div>
      </div>

      <div class="flex-1 overflow-y-auto p-4 space-y-3">
        <p v-if="cartStore.lines.length === 0" class="text-xs text-text-secondary text-center py-8">
          Cart is empty
        </p>

        <div v-for="line in cartStore.lines" :key="line.lineKey" class="rounded-xl border border-custom-border p-3">
          <div class="flex items-start justify-between gap-2">
            <div class="min-w-0">
              <p class="text-xs font-bold truncate">{{ line.productName }}</p>
              <p class="text-[10px] text-text-secondary truncate">
                {{ line.variantName }}<template v-if="line.optionNames.length"> · {{ line.optionNames.join(', ') }}</template>
              </p>
            </div>
            <button type="button" class="text-[10px] text-error font-semibold" @click="cartStore.remove(line.lineKey)">
              Remove
            </button>
          </div>
          <div class="mt-2 flex items-center justify-between">
            <div class="flex items-center gap-2">
              <button type="button" class="w-6 h-6 rounded-lg border border-custom-border text-xs" @click="cartStore.decrement(line.lineKey)">−</button>
              <span class="text-xs tabular-nums">{{ line.qty }}</span>
              <button type="button" class="w-6 h-6 rounded-lg border border-custom-border text-xs" @click="cartStore.increment(line.lineKey)">+</button>
            </div>
            <p class="text-xs font-bold tabular-nums">{{ formatRupiah(toMinor(line.unitPrice) * BigInt(line.qty)) }}</p>
          </div>
        </div>
      </div>

      <div class="p-5 border-t border-white/40 space-y-3">
        <div class="flex items-center justify-between">
          <span class="text-xs font-semibold text-text-secondary">Subtotal</span>
          <span class="text-lg font-black tabular-nums">{{ formatRupiah(cartStore.subtotalMinor) }}</span>
        </div>
        <p class="text-[10px] text-text-secondary">Before tax and service charge (charged by the Order Engine).</p>
        <button
          type="button"
          class="w-full rounded-xl bg-primary px-4 py-3 text-xs font-bold text-surface disabled:opacity-40"
          :disabled="cartStore.lines.length === 0 || isLocked"
          @click="openCheckout"
        >
          Checkout
        </button>
      </div>
    </aside>

    <!-- ========================================== -->
    <!-- MODIFIER PICKER                             -->
    <!-- ========================================== -->
    <div v-if="selected" class="fixed inset-0 z-50 flex items-center justify-center bg-black/30 p-4" @click.self="selected = null">
      <div class="w-full max-w-md rounded-2xl bg-surface p-6 shadow-xl" role="dialog" aria-modal="true">
        <h2 class="text-sm font-bold">{{ selected.product.name }} · {{ selected.variant.name }}</h2>
        <p class="text-[11px] text-text-secondary mt-1">{{ formatRupiah(toMinor(selected.variant.price)) }}</p>

        <div class="mt-4 space-y-4 max-h-96 overflow-y-auto">
          <fieldset v-for="group in selected.variant.modifier_groups" :key="group.id">
            <legend class="text-xs font-bold">
              {{ group.name }}
              <span class="text-[10px] font-normal text-text-secondary">
                ({{ group.effective_min_select }}–{{ group.effective_max_select }})
              </span>
            </legend>
            <div class="mt-2 space-y-1.5">
              <label
                v-for="option in group.options"
                :key="option.id"
                class="flex items-center justify-between gap-2 rounded-lg border border-custom-border px-3 py-2 text-xs"
                :class="option.status !== 'available' ? 'opacity-50' : 'cursor-pointer'"
              >
                <span class="flex items-center gap-2">
                  <input
                    :type="group.selection_type === 'single' ? 'radio' : 'checkbox'"
                    :name="`group-${group.id}`"
                    :checked="selectedOptions[group.id]?.includes(option.id)"
                    :disabled="option.status !== 'available'"
                    @change="toggleOption(group, option)"
                  />
                  {{ option.name }}
                  <span v-if="option.status === 'outlet_sold_out'" class="text-[10px] uppercase text-text-secondary">Habis</span>
                </span>
                <span class="tabular-nums text-text-secondary">
                  {{ toMinor(option.price_delta) === 0n ? '' : `+ ${formatRupiah(toMinor(option.price_delta))}` }}
                </span>
              </label>
            </div>
          </fieldset>
        </div>

        <div class="mt-5 flex justify-end gap-2">
          <button type="button" class="rounded-xl border border-custom-border px-4 py-2 text-xs font-semibold" @click="selected = null">
            Cancel
          </button>
          <button
            type="button"
            class="rounded-xl bg-primary px-4 py-2 text-xs font-semibold text-surface disabled:opacity-40"
            :disabled="!selectionValid"
            @click="confirmVariant"
          >
            Add to cart
          </button>
        </div>
      </div>
    </div>

    <!-- ========================================== -->
    <!-- CHANNEL SWITCH DIALOG                       -->
    <!-- ========================================== -->
    <div v-if="pendingChannel" class="fixed inset-0 z-50 flex items-center justify-center bg-black/30 p-4">
      <div class="w-full max-w-sm rounded-2xl bg-surface p-6 shadow-xl" role="alertdialog" aria-modal="true">
        <h2 class="text-sm font-bold">Switch to {{ pendingChannel.name }}?</h2>
        <p class="text-[11px] text-text-secondary mt-2">
          The cart has {{ cartStore.itemCount }} item(s) priced for
          <strong>{{ catalogStore.activeChannel?.name }}</strong>. Prices are never recalculated silently.
        </p>
        <div class="mt-5 flex flex-col gap-2">
          <button type="button" class="rounded-xl border border-custom-border px-4 py-2 text-xs font-semibold" @click="stayOnChannel">
            Stay on {{ catalogStore.activeChannel?.name }}
          </button>
          <button type="button" class="rounded-xl bg-primary px-4 py-2 text-xs font-semibold text-surface" @click="switchAndClear">
            Clear cart & switch to {{ pendingChannel.name }}
          </button>
        </div>
      </div>
    </div>

    <!-- ========================================== -->
    <!-- ORDER DIALOGS                               -->
    <!-- ========================================== -->
    <CheckoutDrawer
      :is-open="isCheckoutOpen"
      :channel-id="catalogStore.activeChannelId"
      :lines="cartStore.lines"
      @close="isCheckoutOpen = false"
      @paid="handlePaid"
      @partial-opened="handlePartialOpened"
      @open-drawer="openDrawerForCashLeg"
      @offline-paid="handleOfflinePaid"
      @catalog-changed="handleCatalogChanged"
      @shift-ended="handleShiftEnded"
      @grace-exhausted="handleGraceExhausted"
    />

    <OrderHistoryPanel
      :is-open="isHistoryOpen"
      @close="isHistoryOpen = false"
      @select="openHistoryOrder"
      @shift-ended="handleShiftEnded"
    />

    <OrderReceipt
      :is-open="isReceiptOpen"
      :order="receiptOrder"
      :can-refund="canRefundOrder"
      @close="isReceiptOpen = false"
      @refund="openRefund"
    />

    <PartiallyPaidRecoveryModal
      :is-open="isPartialOpen"
      @close="isPartialOpen = false"
      @completed="handlePartialCompleted"
      @open-drawer="openDrawerForCashLeg"
    />

    <OrderRefundModal
      :is-open="isRefundOpen"
      :order="refundOrder"
      @close="isRefundOpen = false"
      @refunded="handleRefunded"
    />

    <OfflineReceipt
      :is-open="isOfflineReceiptOpen"
      :order="offlineReceiptOrder"
      @close="isOfflineReceiptOpen = false"
    />

    <CashDrawerDrawer
      :is-open="isCashDrawerOpen"
      @close="isCashDrawerOpen = false"
      @shift-ended="handleShiftEnded('shift_not_open')"
    />

    <XReportModal :is-open="isXReportOpen" @close="isXReportOpen = false" />
  </div>
</template>

<style scoped>
.animate-fade-in {
  animation: fadeIn 0.4s ease-out forwards;
}
@keyframes fadeIn {
  from { opacity: 0; transform: translateY(8px); }
  to { opacity: 1; transform: translateY(0); }
}
.absolute { position: absolute; }
.inset-0 { top: 0; right: 0; bottom: 0; left: 0; }
</style>
