<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { newIdempotencyKey } from '@shared/utils/idempotencyKey';
import ProductDetailModal from '@/features/self-order/components/ProductDetailModal.vue';
import { usePublicSelfOrderStore } from '@/features/self-order/stores/publicSelfOrderStore';
import { formatCurrency, formatTime } from '@/features/self-order/utils/format';
import type {
  SelfOrderCartLine,
  SelfOrderItemPayload,
  SelfOrderProduct,
  SelfOrderRequestStatus,
} from '@/features/self-order/types/selfOrder';

defineOptions({ name: 'PublicSelfOrderPage' });

type SelfOrderView = 'menu' | 'review' | 'status';

const route = useRoute();
const store = usePublicSelfOrderStore();

const view = ref<SelfOrderView>('menu');
const selectedCategory = ref<string>('all');
const activeProduct = ref<SelfOrderProduct | null>(null);
const cart = ref<SelfOrderCartLine[]>([]);
const guestName = ref<string>('');
const orderNote = ref<string>('');
const submitKey = ref<string>(newIdempotencyKey());
const isOnline = ref<boolean>(
  typeof navigator === 'undefined' ? true : navigator.onLine !== false,
);
const failedImages = ref<Record<string, boolean>>({});
let lineSequence = 0;
let pollTimer: ReturnType<typeof setInterval> | null = null;

const token = computed<string>(() => {
  const value = route.params.token;
  return Array.isArray(value) ? (value[0] ?? '') : (value ?? '');
});

const menu = computed(() => store.menu);

const filteredProducts = computed<SelfOrderProduct[]>(() => {
  const products = menu.value?.products ?? [];
  if (selectedCategory.value === 'all') return products;
  return products.filter((product) => product.category?.slug === selectedCategory.value);
});

const cartCount = computed<number>(() => cart.value.reduce((total, line) => total + line.qty, 0));

const localEstimate = computed<number>(() =>
  cart.value.reduce((total, line) => total + Math.round(Number(line.line_total) * 100), 0),
);

const quotePayload = computed(() => ({
  guest_name: guestName.value.trim() === '' ? null : guestName.value.trim().slice(0, 60),
  order_note: orderNote.value.trim() === '' ? null : orderNote.value.trim().slice(0, 250),
  items: cart.value.map<SelfOrderItemPayload>((line) => ({
    product_ref: line.product_ref,
    variant_ref: line.variant_ref,
    qty: line.qty,
    modifiers: line.modifiers.map((modifier) => modifier.modifier_ref),
    item_note: line.item_note,
  })),
}));

const canSubmit = computed<boolean>(
  () =>
    isOnline.value &&
    !store.isSubmitting &&
    !store.isQuoting &&
    store.quote !== null &&
    cart.value.length > 0 &&
    menu.value?.is_accepting_orders === true,
);

const productStartingPrice = (product: SelfOrderProduct): string => {
  const available = product.variants.filter((variant) => variant.is_available);
  const prices = available.map((variant) => Number(variant.price)).filter((price) => Number.isFinite(price));
  if (prices.length === 0) return 'Habis';
  return formatCurrency(Math.min(...prices));
};

const isProductSoldOut = (product: SelfOrderProduct): boolean =>
  !product.variants.some((variant) => variant.is_available);

const openProduct = (product: SelfOrderProduct): void => {
  if (!menu.value?.is_accepting_orders || isProductSoldOut(product)) return;
  activeProduct.value = product;
};

const markImageFailed = (productRef: string): void => {
  failedImages.value = { ...failedImages.value, [productRef]: true };
};

const addToCart = (line: Omit<SelfOrderCartLine, 'key'>): void => {
  lineSequence += 1;
  cart.value = [...cart.value, { ...line, key: `line-${lineSequence}` }];
  activeProduct.value = null;
};

const removeLine = (key: string): void => {
  cart.value = cart.value.filter((line) => line.key !== key);
};

const adjustLineQty = (key: string, delta: number): void => {
  cart.value = cart.value.map((line) =>
    line.key === key
      ? {
          ...line,
          qty: Math.min(99, Math.max(1, line.qty + delta)),
        }
      : line,
  );
  recalcLineTotals();
};

const recalcLineTotals = (): void => {
  cart.value = cart.value.map((line) => {
    const unitCents =
      Math.round(Number(line.unit_price) * 100) + Math.round(Number(line.modifiers_total) * 100);
    return {
      ...line,
      line_total: ((unitCents * line.qty) / 100).toFixed(2),
    };
  });
};

const refreshQuote = async (): Promise<void> => {
  if (cart.value.length === 0) {
    store.quote = null;
    return;
  }
  await store.loadQuote(token.value, quotePayload.value);
};

const openReview = (): void => {
  if (cart.value.length === 0 || !menu.value?.is_accepting_orders) return;
  store.resetError();
  submitKey.value = newIdempotencyKey();
  view.value = 'review';
  void refreshQuote();
};

const backToMenu = (): void => {
  store.resetError();
  view.value = 'menu';
};

const showStatus = (): void => {
  store.resetError();
  view.value = 'status';
};

const addAnotherOrder = (): void => {
  store.resetError();
  view.value = 'menu';
  selectedCategory.value = 'all';
};

const submitOrder = async (): Promise<void> => {
  if (!canSubmit.value || !store.quote) return;

  const success = await store.submit(
    token.value,
    {
      ...quotePayload.value,
      expected_total: store.quote.estimated_total,
    },
    submitKey.value,
  );

  if (success) {
    cart.value = [];
    guestName.value = '';
    orderNote.value = '';
    view.value = 'status';
    return;
  }

  if (store.errorCode === 'price_changed') {
    submitKey.value = newIdempotencyKey();
    await refreshQuote();
  } else if (store.errorCode === 'idempotency_key_payload_mismatch') {
    submitKey.value = newIdempotencyKey();
  }
};

const refreshStatus = async (): Promise<void> => {
  if (!isOnline.value) return;
  await store.refreshRequest(token.value);
};

const cancelRequest = async (): Promise<void> => {
  if (!isOnline.value || store.isCancelling) return;
  await store.cancelRequest(token.value);
};

const retryLoad = async (): Promise<void> => {
  await loadPage();
};

const loadPage = async (): Promise<void> => {
  store.reset();
  cart.value = [];
  activeProduct.value = null;
  view.value = 'menu';
  selectedCategory.value = 'all';

  const ok = await store.loadMenu(token.value);
  if (!ok) return;

  if (store.readTracking(token.value)) {
    await store.refreshRequest(token.value);
  }
};

const statusLabel = (status: SelfOrderRequestStatus): string => {
  switch (status) {
    case 'pending_confirmation':
      return 'Menunggu Konfirmasi Kasir';
    case 'confirmed':
      return 'Pesanan Diterima';
    case 'rejected':
      return 'Pesanan Ditolak';
    case 'expired':
      return 'Pesanan Kedaluwarsa';
    case 'cancelled':
      return 'Pesanan Dibatalkan';
    default:
      return status;
  }
};

const statusTone = (status: SelfOrderRequestStatus): string => {
  switch (status) {
    case 'confirmed':
      return 'border-success/30 bg-success/10 text-success';
    case 'rejected':
    case 'cancelled':
      return 'border-error/30 bg-error/10 text-error';
    case 'expired':
      return 'border-warning/30 bg-warning/10 text-warning';
    default:
      return 'border-primary/30 bg-primary/10 text-primary';
  }
};

const statusDescription = (status: SelfOrderRequestStatus): string => {
  switch (status) {
    case 'pending_confirmation':
      return 'Pesanan sedang menunggu konfirmasi kasir. Jangan tutup halaman ini sampai status berubah.';
    case 'confirmed':
      return store.request?.open_bill_round_no
        ? `Pesanan sudah dikirim ke dapur (ronde ${store.request.open_bill_round_no}). Silakan santai, bayar di kasir saat selesai.`
        : 'Pesanan sudah dikonfirmasi kasir. Silakan bayar di kasir saat selesai.';
    case 'rejected':
      return store.request?.reject_reason
        ? `Alasan: ${store.request.reject_reason}. Silakan panggil staf untuk bantuan.`
        : 'Pesanan tidak dapat diproses kasir. Silakan panggil staf.';
    case 'expired':
      return 'Pesanan melewati batas waktu konfirmasi. Silakan kirim ulang pesanan.';
    case 'cancelled':
      return 'Pesanan sudah dibatalkan.';
    default:
      return '';
  }
};

const loadErrorTitle = computed<string>(() => {
  if (store.loadErrorCode === 'table_qr_not_found') return 'QR Tidak Valid';
  if (store.loadErrorCode === 'self_order_disabled') return 'Self Order Tidak Tersedia';
  return 'Menu Tidak Dapat Dimuat';
});

const loadErrorIcon = computed<string>(() =>
  store.loadErrorCode === 'table_qr_not_found' ? '!' : 'i',
);

watch(
  token,
  () => {
    void loadPage();
  },
);

watch(
  cart,
  () => {
    if (view.value === 'review') {
      submitKey.value = newIdempotencyKey();
      void refreshQuote();
    }
  },
  { deep: true },
);

const handleOnline = (): void => {
  isOnline.value = true;
};

const handleOffline = (): void => {
  isOnline.value = false;
};

const handleVisibilityChange = (): void => {
  if (
    typeof document !== 'undefined' &&
    !document.hidden &&
    view.value === 'status' &&
    store.request?.status === 'pending_confirmation' &&
    isOnline.value
  ) {
    void store.refreshRequest(token.value);
  }
};

onMounted(() => {
  if (typeof window !== 'undefined') {
    window.addEventListener('online', handleOnline);
    window.addEventListener('offline', handleOffline);
  }
  if (typeof document !== 'undefined') {
    document.addEventListener('visibilitychange', handleVisibilityChange);
  }
  pollTimer = setInterval(() => {
    if (
      (typeof document === 'undefined' || !document.hidden) &&
      view.value === 'status' &&
      store.request?.status === 'pending_confirmation' &&
      isOnline.value
    ) {
      void store.refreshRequest(token.value);
    }
  }, 5000);
  void loadPage();
});

onBeforeUnmount(() => {
  if (typeof window !== 'undefined') {
    window.removeEventListener('online', handleOnline);
    window.removeEventListener('offline', handleOffline);
  }
  if (typeof document !== 'undefined') {
    document.removeEventListener('visibilitychange', handleVisibilityChange);
  }
  if (pollTimer !== null) {
    clearInterval(pollTimer);
    pollTimer = null;
  }
});
</script>

<template>
  <div class="min-h-screen bg-background px-4 py-5 text-text-primary sm:px-6 sm:py-8">
    <div class="mx-auto flex w-full max-w-5xl flex-col gap-5">
      <header class="flex items-start justify-between gap-3 rounded-3xl border border-custom-border bg-surface p-4 shadow-sm sm:p-5">
        <div class="flex min-w-0 items-center gap-3">
          <button
            v-if="view !== 'menu'"
            type="button"
            class="flex h-10 w-10 shrink-0 items-center justify-center rounded-2xl border border-custom-border bg-background text-text-primary"
            aria-label="Kembali ke menu"
            data-testid="self-order-back"
            @click="backToMenu"
          >
            <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true">
              <path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7" />
            </svg>
          </button>
          <div class="min-w-0">
            <p class="text-[10px] font-bold uppercase tracking-[0.2em] text-text-secondary">Pesan Mandiri</p>
            <h1 class="truncate text-lg font-black text-text-primary sm:text-xl" data-testid="self-order-outlet">
              {{ menu?.outlet.display_name ?? 'SelaRasa' }}
            </h1>
            <p v-if="menu" class="mt-0.5 text-xs font-semibold text-text-secondary">
              {{ menu.table_label }}
            </p>
          </div>
        </div>
        <span
          v-if="menu"
          class="shrink-0 rounded-full border px-3 py-1 text-[10px] font-bold uppercase tracking-wide"
          :class="
            menu.is_accepting_orders
              ? 'border-success/30 bg-success/10 text-success'
              : 'border-warning/30 bg-warning/10 text-warning'
          "
        >
          {{ menu.is_accepting_orders ? 'Buka' : 'Tutup' }}
        </span>
      </header>

      <div
        v-if="!isOnline"
        role="status"
        class="rounded-2xl border border-warning/30 bg-warning/10 p-3 text-xs font-semibold text-warning"
        data-testid="self-order-offline-banner"
      >
        Koneksi terputus. Sambungkan internet untuk mengirim atau memeriksa pesanan.
      </div>

      <section
        v-if="store.isLoadingMenu && !menu"
        class="rounded-3xl border border-custom-border bg-surface p-10 text-center text-sm text-text-secondary"
      >
        Memuat menu meja...
      </section>

      <section
        v-else-if="store.loadError && !menu"
        class="rounded-3xl border border-custom-border bg-surface p-8 text-center shadow-sm"
        data-testid="self-order-load-error"
      >
        <div class="mx-auto flex h-14 w-14 items-center justify-center rounded-full bg-error/10 text-xl font-black text-error">
          {{ loadErrorIcon }}
        </div>
        <h2 class="mt-4 text-lg font-black text-text-primary">{{ loadErrorTitle }}</h2>
        <p class="mx-auto mt-1 max-w-md text-sm text-text-secondary">{{ store.loadError }}</p>
        <button
          v-if="store.loadErrorCode !== 'table_qr_not_found'"
          type="button"
          class="mt-5 rounded-2xl bg-primary px-5 py-3 text-sm font-bold text-white"
          @click="retryLoad"
        >
          Coba Lagi
        </button>
      </section>

      <template v-else-if="menu">
        <div
          v-if="view === 'menu' && store.request"
          class="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-custom-border bg-surface p-3 text-xs shadow-sm"
          data-testid="self-order-last-request-banner"
        >
          <div class="flex items-center gap-2">
            <span class="font-bold text-text-primary">Pesanan terakhir {{ store.request.request_code }}</span>
            <span class="rounded-full border px-2 py-0.5 text-[10px] font-bold uppercase" :class="statusTone(store.request.status)">
              {{ statusLabel(store.request.status) }}
            </span>
          </div>
          <button
            type="button"
            class="rounded-xl border border-custom-border px-3 py-1.5 font-bold text-primary hover:bg-background"
            @click="showStatus"
          >
            Lihat Status
          </button>
        </div>

        <section
          v-if="view === 'menu' && !menu.is_accepting_orders"
          role="alert"
          class="rounded-2xl border border-warning/30 bg-warning/10 p-4 text-sm font-semibold text-warning"
          data-testid="self-order-unavailable-banner"
        >
          Self order sedang tidak tersedia.
          <span v-if="menu.unavailable_reason" class="block text-xs font-medium">{{ menu.unavailable_reason }}</span>
        </section>

        <!-- MENU VIEW -->
        <template v-if="view === 'menu'">
          <nav
            v-if="menu.categories.length > 0"
            class="-mx-1 flex gap-2 overflow-x-auto px-1 pb-1"
            aria-label="Kategori menu"
          >
            <button
              type="button"
              class="shrink-0 rounded-full border px-4 py-2 text-xs font-bold transition-colors"
              :class="
                selectedCategory === 'all'
                  ? 'border-primary bg-primary text-white'
                  : 'border-custom-border bg-surface text-text-secondary'
              "
              data-testid="self-order-category-all"
              @click="selectedCategory = 'all'"
            >
              Semua
            </button>
            <button
              v-for="category in menu.categories"
              :key="category.slug"
              type="button"
              class="shrink-0 rounded-full border px-4 py-2 text-xs font-bold transition-colors"
              :class="
                selectedCategory === category.slug
                  ? 'border-primary bg-primary text-white'
                  : 'border-custom-border bg-surface text-text-secondary'
              "
              :data-testid="`self-order-category-${category.slug}`"
              @click="selectedCategory = category.slug"
            >
              {{ category.name }}
            </button>
          </nav>

          <div
            v-if="filteredProducts.length === 0"
            class="rounded-3xl border border-custom-border bg-surface p-8 text-center text-sm text-text-secondary"
          >
            Belum ada menu yang tersedia di kategori ini.
          </div>

          <div v-else class="grid grid-cols-2 gap-3 sm:gap-4 lg:grid-cols-3">
            <button
              v-for="product in filteredProducts"
              :key="product.product_ref"
              type="button"
              :disabled="!menu.is_accepting_orders || isProductSoldOut(product)"
              class="group flex flex-col overflow-hidden rounded-3xl border border-custom-border bg-surface text-left shadow-sm transition-shadow hover:shadow-md disabled:cursor-not-allowed disabled:opacity-60"
              :data-testid="`self-order-product-${product.product_ref}`"
              @click="openProduct(product)"
            >
              <div class="relative aspect-[4/3] w-full overflow-hidden bg-background">
                <img
                  v-if="product.image_url && !failedImages[product.product_ref]"
                  :src="product.image_url"
                  :alt="product.name"
                  loading="lazy"
                  class="h-full w-full object-cover transition-transform group-hover:scale-105"
                  @error="markImageFailed(product.product_ref)"
                />
                <div
                  v-else
                  class="flex h-full w-full items-center justify-center bg-primary/10 text-2xl font-black text-primary"
                >
                  {{ product.name.slice(0, 1) }}
                </div>
                <span
                  v-if="isProductSoldOut(product)"
                  class="absolute left-2 top-2 rounded-full bg-error px-2 py-0.5 text-[10px] font-bold uppercase text-white"
                >
                  Habis
                </span>
              </div>
              <div class="flex flex-1 flex-col gap-1 p-3">
                <p class="line-clamp-2 text-sm font-bold text-text-primary">{{ product.name }}</p>
                <p v-if="product.description" class="line-clamp-2 text-[11px] text-text-secondary">
                  {{ product.description }}
                </p>
                <div class="mt-auto flex items-center justify-between gap-2 pt-2">
                  <span class="text-sm font-black tabular-nums text-primary">
                    {{ isProductSoldOut(product) ? 'Habis' : productStartingPrice(product) }}
                  </span>
                  <span
                    v-if="menu.is_accepting_orders && !isProductSoldOut(product)"
                    class="flex h-8 w-8 items-center justify-center rounded-full bg-primary text-lg font-bold leading-none text-white"
                    aria-hidden="true"
                  >
                    +
                  </span>
                </div>
              </div>
            </button>
          </div>

          <div
            v-if="cartCount > 0 && menu.is_accepting_orders"
            class="sticky bottom-3 z-20 mt-2 flex items-center justify-between gap-3 rounded-3xl border border-custom-border bg-surface p-3 shadow-xl"
          >
            <div class="min-w-0">
              <p class="text-[10px] font-bold uppercase tracking-wide text-text-secondary">
                {{ cartCount }} item di pesanan
              </p>
              <p class="text-base font-black tabular-nums text-text-primary">
                {{ formatCurrency(localEstimate / 100) }}
              </p>
            </div>
            <button
              type="button"
              class="rounded-2xl bg-primary px-5 py-3 text-sm font-black text-white shadow-md"
              data-testid="self-order-review-button"
              @click="openReview"
            >
              Lihat Pesanan
            </button>
          </div>
        </template>

        <!-- REVIEW VIEW -->
        <template v-else-if="view === 'review'">
          <section class="rounded-3xl border border-custom-border bg-surface p-4 shadow-sm sm:p-5">
            <div class="mb-4 flex items-center justify-between gap-3">
              <div>
                <h2 class="text-lg font-black text-text-primary">Review Pesanan</h2>
                <p class="text-xs text-text-secondary">{{ menu.table_label }} · {{ cartCount }} item</p>
              </div>
              <button
                type="button"
                class="rounded-xl border border-custom-border px-3 py-1.5 text-xs font-bold text-text-secondary"
                @click="backToMenu"
              >
                Tambah Item
              </button>
            </div>

            <div v-if="cart.length === 0" class="rounded-2xl bg-background p-5 text-center text-sm text-text-secondary">
              Pesanan masih kosong.
            </div>

            <div v-else class="space-y-3">
              <article
                v-for="line in cart"
                :key="line.key"
                class="rounded-2xl border border-custom-border bg-background p-3"
                data-testid="self-order-cart-line"
              >
                <div class="flex items-start justify-between gap-3">
                  <div class="min-w-0">
                    <p class="text-sm font-bold text-text-primary">{{ line.name }}</p>
                    <p class="text-[11px] text-text-secondary">{{ line.variant_name }}</p>
                    <p v-if="line.modifiers.length > 0" class="mt-1 text-[11px] text-text-secondary">
                      {{ line.modifiers.map((modifier) => modifier.name).join(', ') }}
                    </p>
                    <p v-if="line.item_note" class="mt-1 text-[11px] italic text-text-secondary">
                      Catatan: {{ line.item_note }}
                    </p>
                  </div>
                  <button
                    type="button"
                    class="text-xs font-bold text-error"
                    :aria-label="`Hapus ${line.name}`"
                    @click="removeLine(line.key)"
                  >
                    Hapus
                  </button>
                </div>
                <div class="mt-3 flex items-center justify-between gap-3">
                  <div class="flex items-center gap-2 rounded-full border border-custom-border bg-surface p-1">
                    <button
                      type="button"
                      class="flex h-7 w-7 items-center justify-center rounded-full text-sm font-bold disabled:opacity-40"
                      :disabled="line.qty <= 1"
                      aria-label="Kurangi jumlah item"
                      @click="adjustLineQty(line.key, -1)"
                    >
                      −
                    </button>
                    <span class="w-6 text-center text-sm font-black tabular-nums">{{ line.qty }}</span>
                    <button
                      type="button"
                      class="flex h-7 w-7 items-center justify-center rounded-full text-sm font-bold disabled:opacity-40"
                      :disabled="line.qty >= 99"
                      aria-label="Tambah jumlah item"
                      @click="adjustLineQty(line.key, 1)"
                    >
                      +
                    </button>
                  </div>
                  <span class="text-sm font-black tabular-nums text-text-primary">
                    {{ formatCurrency(line.line_total) }}
                  </span>
                </div>
              </article>
            </div>

            <div class="mt-5 grid gap-3">
              <div>
                <label for="self-order-guest-name" class="mb-1.5 block text-xs font-bold text-text-secondary">
                  Nama tamu (opsional)
                </label>
                <input
                  id="self-order-guest-name"
                  v-model="guestName"
                  type="text"
                  maxlength="60"
                  autocomplete="name"
                  placeholder="Contoh: Budi"
                  class="w-full rounded-2xl border border-custom-border bg-background px-4 py-3 text-sm outline-none focus:border-primary"
                />
              </div>
              <div>
                <label for="self-order-order-note" class="mb-1.5 block text-xs font-bold text-text-secondary">
                  Catatan pesanan (opsional)
                </label>
                <textarea
                  id="self-order-order-note"
                  v-model="orderNote"
                  rows="2"
                  maxlength="250"
                  placeholder="Contoh: hidangan anak-anak dahulu"
                  class="w-full rounded-2xl border border-custom-border bg-background px-4 py-3 text-sm outline-none focus:border-primary"
                ></textarea>
              </div>
            </div>
          </section>

          <section class="rounded-3xl border border-custom-border bg-surface p-4 shadow-sm sm:p-5">
            <h3 class="text-sm font-black text-text-primary">Estimasi Pembayaran</h3>
            <div v-if="store.isQuoting" class="mt-3 text-xs text-text-secondary">Menghitung total...</div>
            <div v-else-if="store.quoteError" class="mt-3 rounded-2xl border border-error/30 bg-error/5 p-3 text-xs font-semibold text-error">
              {{ store.quoteError }}
            </div>
            <dl v-else-if="store.quote" class="mt-3 space-y-2 text-sm">
              <div class="flex items-center justify-between">
                <dt class="text-text-secondary">Subtotal</dt>
                <dd class="font-semibold tabular-nums">{{ formatCurrency(store.quote.subtotal) }}</dd>
              </div>
              <div v-if="Number(store.quote.service_charge_amount) > 0" class="flex items-center justify-between">
                <dt class="text-text-secondary">Service charge</dt>
                <dd class="font-semibold tabular-nums">{{ formatCurrency(store.quote.service_charge_amount) }}</dd>
              </div>
              <div v-if="Number(store.quote.tax_amount) > 0" class="flex items-center justify-between">
                <dt class="text-text-secondary">Pajak</dt>
                <dd class="font-semibold tabular-nums">{{ formatCurrency(store.quote.tax_amount) }}</dd>
              </div>
              <div class="flex items-center justify-between border-t border-custom-border pt-2">
                <dt class="text-base font-black text-text-primary">Estimasi Total</dt>
                <dd class="text-lg font-black tabular-nums text-primary" data-testid="self-order-estimated-total">
                  {{ formatCurrency(store.quote.estimated_total) }}
                </dd>
              </div>
            </dl>
            <p class="mt-3 text-[11px] text-text-secondary">
              Harga final dihitung server dan dikonfirmasi kasir saat pembayaran di kasir.
            </p>
          </section>

          <div
            v-if="store.errorMessage"
            role="alert"
            class="rounded-2xl border border-error/30 bg-error/5 p-3 text-xs font-semibold text-error"
            data-testid="self-order-submit-error"
          >
            {{ store.errorMessage }}
          </div>

          <button
            type="button"
            class="w-full rounded-2xl bg-primary px-5 py-4 text-base font-black text-white shadow-md disabled:cursor-not-allowed disabled:opacity-50"
            :disabled="!canSubmit"
            data-testid="self-order-submit"
            @click="submitOrder"
          >
            {{ store.isSubmitting ? 'Mengirim Pesanan...' : 'Kirim Pesanan' }}
          </button>
          <p class="text-center text-[11px] text-text-secondary">
            Pesanan akan diterima dapur setelah dikonfirmasi kasir. Pembayaran dilakukan di kasir.
          </p>
        </template>

        <!-- STATUS VIEW -->
        <template v-else-if="view === 'status'">
          <section
            v-if="!store.request"
            class="rounded-3xl border border-custom-border bg-surface p-8 text-center text-sm text-text-secondary"
          >
            Belum ada pesanan untuk meja ini.
            <button type="button" class="mt-4 block w-full rounded-2xl bg-primary px-5 py-3 font-bold text-white" @click="backToMenu">
              Lihat Menu
            </button>
          </section>

          <template v-else>
            <section class="rounded-3xl border border-custom-border bg-surface p-5 text-center shadow-sm" data-testid="self-order-status-card">
              <span
                class="inline-flex rounded-full border px-3 py-1 text-[10px] font-bold uppercase tracking-wide"
                :class="statusTone(store.request.status)"
                data-testid="self-order-status-badge"
              >
                {{ statusLabel(store.request.status) }}
              </span>
              <h2 class="mt-3 text-2xl font-black text-text-primary">{{ store.request.request_code }}</h2>
              <p class="mt-1 text-xs font-semibold text-text-secondary">
                {{ store.request.table_label ?? menu.table_label }}
                <span v-if="store.request.guest_name"> · {{ store.request.guest_name }}</span>
              </p>
              <p class="mt-3 text-sm text-text-secondary">{{ statusDescription(store.request.status) }}</p>
              <p
                v-if="store.request.status === 'pending_confirmation' && store.request.expires_at"
                class="mt-2 text-[11px] font-semibold text-text-secondary"
              >
                Berlaku sampai {{ formatTime(store.request.expires_at) }}
              </p>
              <div
                v-if="store.request.status === 'confirmed'"
                class="mt-4 rounded-2xl border border-success/30 bg-success/10 p-3 text-xs font-bold text-success"
              >
                Bayar di kasir saat selesai makan
              </div>
            </section>

            <section class="rounded-3xl border border-custom-border bg-surface p-4 shadow-sm sm:p-5">
              <h3 class="text-sm font-black text-text-primary">Rincian Pesanan</h3>
              <div class="mt-3 space-y-3">
                <article
                  v-for="(item, index) in store.request.items"
                  :key="`${item.name}-${index}`"
                  class="flex items-start justify-between gap-3 rounded-2xl bg-background p-3"
                >
                  <div class="min-w-0">
                    <p class="text-sm font-bold text-text-primary">{{ item.qty }}× {{ item.name }}</p>
                    <p class="text-[11px] text-text-secondary">{{ item.variant_name }}</p>
                    <p v-if="item.modifiers.length > 0" class="mt-1 text-[11px] text-text-secondary">
                      {{ item.modifiers.map((modifier) => modifier.name).join(', ') }}
                    </p>
                    <p v-if="item.item_note" class="mt-1 text-[11px] italic text-text-secondary">
                      Catatan: {{ item.item_note }}
                    </p>
                  </div>
                  <span class="shrink-0 text-sm font-bold tabular-nums text-text-primary">
                    {{ formatCurrency(item.line_total) }}
                  </span>
                </article>
              </div>

              <dl class="mt-4 space-y-2 border-t border-custom-border pt-3 text-sm">
                <div class="flex items-center justify-between">
                  <dt class="text-text-secondary">Subtotal</dt>
                  <dd class="font-semibold tabular-nums">{{ formatCurrency(store.request.subtotal) }}</dd>
                </div>
                <div v-if="Number(store.request.service_charge_amount) > 0" class="flex items-center justify-between">
                  <dt class="text-text-secondary">Service charge</dt>
                  <dd class="font-semibold tabular-nums">{{ formatCurrency(store.request.service_charge_amount) }}</dd>
                </div>
                <div v-if="Number(store.request.tax_amount) > 0" class="flex items-center justify-between">
                  <dt class="text-text-secondary">Pajak</dt>
                  <dd class="font-semibold tabular-nums">{{ formatCurrency(store.request.tax_amount) }}</dd>
                </div>
                <div class="flex items-center justify-between border-t border-custom-border pt-2">
                  <dt class="text-base font-black text-text-primary">Estimasi Total</dt>
                  <dd class="text-lg font-black tabular-nums text-primary">
                    {{ formatCurrency(store.request.estimated_total) }}
                  </dd>
                </div>
              </dl>
              <p v-if="store.request.order_note" class="mt-3 text-xs italic text-text-secondary">
                Catatan pesanan: {{ store.request.order_note }}
              </p>
            </section>

            <div
              v-if="store.errorMessage"
              role="alert"
              class="rounded-2xl border border-error/30 bg-error/5 p-3 text-xs font-semibold text-error"
            >
              {{ store.errorMessage }}
            </div>

            <div class="grid gap-2 sm:grid-cols-2">
              <button
                type="button"
                class="rounded-2xl bg-primary px-5 py-3.5 text-sm font-black text-white shadow-md"
                data-testid="self-order-add-another"
                @click="addAnotherOrder"
              >
                Tambah Pesanan
              </button>
              <button
                type="button"
                class="rounded-2xl border border-custom-border bg-surface px-5 py-3.5 text-sm font-bold text-text-primary disabled:opacity-50"
                :disabled="!isOnline"
                data-testid="self-order-refresh-status"
                @click="refreshStatus"
              >
                Muat Ulang Status
              </button>
              <button
                v-if="store.request.status === 'pending_confirmation'"
                type="button"
                class="rounded-2xl border border-error/30 bg-error/5 px-5 py-3.5 text-sm font-bold text-error disabled:opacity-50 sm:col-span-2"
                :disabled="!isOnline || store.isCancelling"
                data-testid="self-order-cancel"
                @click="cancelRequest"
              >
                {{ store.isCancelling ? 'Membatalkan...' : 'Batalkan Pesanan' }}
              </button>
            </div>
          </template>
        </template>
      </template>
    </div>

    <ProductDetailModal
      :product="activeProduct"
      @close="activeProduct = null"
      @add="addToCart"
    />
  </div>
</template>
