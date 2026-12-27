<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useAuthStore } from '@/shared/stores/authStore';
import { useActiveOutletStore } from '@/shared/stores/activeOutletStore';
import { usePaymentLinkStore } from '@/features/payment-links/stores/paymentLinkStore';
import type {
  PaymentFulfillmentMode,
  PaymentLink,
  PaymentLinkStatus,
  RemotePaymentMethod,
} from '@shared/types/payment';

defineOptions({ name: 'PaymentLinksPage' });

const STATUS_LABELS: Record<PaymentLinkStatus, string> = {
  active: 'Aktif',
  paid: 'Lunas',
  expired: 'Kedaluwarsa',
  cancelled: 'Dibatalkan',
};

const STATUS_CLASSES: Record<PaymentLinkStatus, string> = {
  active: 'bg-primary/10 text-primary',
  paid: 'bg-success/10 text-success',
  expired: 'bg-warning/10 text-warning',
  cancelled: 'bg-error/10 text-error',
};

const METHOD_LABELS: Record<RemotePaymentMethod, string> = {
  va: 'Virtual Account',
  ewallet: 'E-Wallet',
  card_3ds: 'Kartu 3DS',
};

const authStore = useAuthStore();
const outletStore = useActiveOutletStore();
const store = usePaymentLinkStore();

const activeOutletId = computed(() => outletStore.activeOutletId);
const activeOutlet = computed(() => outletStore.activeOutlet);
const isOutletInactive = computed(
  () => activeOutlet.value !== null && !activeOutlet.value.is_active,
);
const role = computed(() => authStore.user?.role ?? '');
const canWrite = computed(() => ['admin', 'manager'].includes(role.value) && !isOutletInactive.value);

const filters = ref<{ status: string; search: string }>({ status: '', search: '' });
const createOpen = ref(false);
const detailOpen = ref(false);
const copiedUrl = ref<string | null>(null);
const cancelReason = ref('Dibatalkan oleh staf');

const createForm = ref({
  sales_channel_id: null as number | null,
  variant_id: null as number | null,
  quantity: 1,
  customer_label: '',
  customer_note: '',
  fulfillment_mode: 'preorder' as PaymentFulfillmentMode,
  suppress_kds: true,
  allowed_channels: [] as RemotePaymentMethod[],
  ttl_minutes: 1440,
});
const draftItems = ref<Array<{ variant_id: number; quantity: number }>>([]);

const selectedLink = computed(() => store.selectedLink);
const latestIssued = computed(() => store.latestIssuedLink);
const selectedVariant = computed(
  () => store.formVariants.find((variant) => variant.id === createForm.value.variant_id) ?? null,
);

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

const formatDateTime = (value: string | null): string => {
  if (!value) return '—';
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? value : date.toLocaleString('id-ID');
};

const tableParams = (page = 1): Record<string, unknown> => {
  const params: Record<string, unknown> = { page, per_page: 15 };
  if (filters.value.status !== '') params.status = filters.value.status;
  if (filters.value.search.trim() !== '') params.search = filters.value.search.trim();
  return params;
};

const applyFilters = async (): Promise<void> => {
  await store.loadLinks(tableParams(1));
};

const changePage = async (page: number): Promise<void> => {
  if (page < 1 || page > store.pagination.last_page) return;
  await store.loadLinks(tableParams(page));
};

const openCreate = (): void => {
  store.clearLatestIssued();
  store.clearFeedback();
  createOpen.value = true;
  const enabled = store.enabledChannels;
  if (createForm.value.allowed_channels.length === 0) {
    createForm.value.allowed_channels = [...enabled];
  }
  if (createForm.value.sales_channel_id === null) {
    const first = store.formSalesChannels.find(
      (channel) => channel.outlet_setting === null || channel.outlet_setting === undefined || channel.outlet_setting.is_active,
    );
    createForm.value.sales_channel_id = first?.id ?? null;
  }
};

const toggleChannel = (method: RemotePaymentMethod): void => {
  const list = createForm.value.allowed_channels;
  createForm.value.allowed_channels = list.includes(method)
    ? list.filter((item) => item !== method)
    : [...list, method];
};

const addDraftItem = (): void => {
  const variantId = createForm.value.variant_id;
  const quantity = Math.max(1, Number(createForm.value.quantity) || 1);
  if (variantId === null) return;

  const existing = draftItems.value.find((item) => item.variant_id === variantId);
  if (existing) {
    existing.quantity += quantity;
  } else {
    draftItems.value.push({ variant_id: variantId, quantity });
  }
  createForm.value.quantity = 1;
};

const removeDraftItem = (variantId: number): void => {
  draftItems.value = draftItems.value.filter((item) => item.variant_id !== variantId);
};

const variantLabel = (variantId: number): string => {
  const variant = store.formVariants.find((item) => item.id === variantId);
  if (!variant) return `Variant #${variantId}`;
  return `${variant.product_name} — ${variant.name} (${variant.sku})`;
};

const submitCreate = async (): Promise<void> => {
  if (!canWrite.value || store.isSaving) return;

  if (createForm.value.sales_channel_id === null) {
    store.errorMessage = 'Pilih sales channel terlebih dahulu.';
    return;
  }
  if (draftItems.value.length === 0) {
    store.errorMessage = 'Tambahkan minimal satu item pesanan.';
    return;
  }
  if (createForm.value.allowed_channels.length === 0) {
    store.errorMessage = 'Pilih minimal satu channel pembayaran remote.';
    return;
  }

  const created = await store.createLink({
    sales_channel_id: createForm.value.sales_channel_id,
    customer_label: createForm.value.customer_label.trim() || null,
    customer_note: createForm.value.customer_note.trim() || null,
    fulfillment_mode: createForm.value.fulfillment_mode,
    suppress_kds: createForm.value.suppress_kds,
    allowed_channels: createForm.value.allowed_channels,
    ttl_minutes: Number(createForm.value.ttl_minutes) || 1440,
    items: draftItems.value.map((item) => ({
      variant_id: item.variant_id,
      quantity: item.quantity,
    })),
  });

  if (created) {
    createOpen.value = false;
    draftItems.value = [];
    createForm.value = {
      ...createForm.value,
      customer_label: '',
      customer_note: '',
      variant_id: null,
      quantity: 1,
    };
    await store.loadLinks(tableParams(1));
  }
};

const openDetail = async (id: number): Promise<void> => {
  detailOpen.value = true;
  store.clearFeedback();
  await store.loadLink(id);
};

const closeDetail = (): void => {
  detailOpen.value = false;
  store.clearSelected();
  store.clearFeedback();
};

const cancelLink = async (link: PaymentLink, reason = 'Dibatalkan oleh staf'): Promise<void> => {
  if (!canWrite.value || store.isSaving) return;
  const updated = await store.cancelLink(link.id, reason);
  if (updated) {
    await store.loadLinks(tableParams(store.pagination.current_page));
  }
};

const cancelSelectedLink = async (): Promise<void> => {
  if (!selectedLink.value) return;
  await cancelLink(selectedLink.value, cancelReason.value.trim() || 'Dibatalkan oleh staf');
};

const reissueLink = async (link: PaymentLink): Promise<void> => {
  if (!canWrite.value || store.isSaving) return;
  const reissued = await store.reissueLink(link.id, { ttl_minutes: 1440 });
  if (reissued) {
    await store.loadLinks(tableParams(store.pagination.current_page));
  }
};

const retryStock = async (orderId: number): Promise<void> => {
  if (!canWrite.value || store.isSaving) return;
  if (await store.retryStock(orderId)) {
    await store.loadLinks(tableParams(store.pagination.current_page));
  }
};

const releaseKds = async (orderId: number): Promise<void> => {
  if (!canWrite.value || store.isSaving) return;
  if (await store.releaseKds(orderId)) {
    await store.loadLinks(tableParams(store.pagination.current_page));
  }
};

const copyIssuedUrl = async (): Promise<void> => {
  const url = latestIssued.value?.public_url ?? latestIssued.value?.url ?? '';
  if (!url || typeof navigator === 'undefined' || !navigator.clipboard) return;
  try {
    await navigator.clipboard.writeText(url);
    copiedUrl.value = url;
    window.setTimeout(() => {
      if (copiedUrl.value === url) copiedUrl.value = null;
    }, 1800);
  } catch {
    copiedUrl.value = null;
  }
};

const loadAll = async (): Promise<void> => {
  await Promise.all([
    store.loadChannels(),
    store.loadLinks(tableParams(1)),
    store.loadFormOptions(),
  ]);
};

onMounted(() => {
  void loadAll();
});

watch(activeOutletId, () => {
  createOpen.value = false;
  detailOpen.value = false;
  store.clearSelected();
  store.clearLatestIssued();
  draftItems.value = [];
  createForm.value.allowed_channels = [];
  void loadAll();
});

watch(
  () => store.enabledChannels,
  (enabled) => {
    if (createForm.value.allowed_channels.length === 0 && enabled.length > 0) {
      createForm.value.allowed_channels = [...enabled];
    }
  },
);
</script>

<template>
  <div data-testid="payment-links-page" class="flex flex-col gap-6 pb-12">
    <header class="flex flex-wrap items-start justify-between gap-3 rounded-3xl border border-custom-border bg-surface p-6 shadow-sm">
      <div>
        <p class="text-[10px] font-bold uppercase tracking-[0.18em] text-text-secondary">Finance</p>
        <h1 class="mt-1 text-2xl font-bold text-text-primary">Link Pembayaran Remote</h1>
        <p class="mt-1 max-w-2xl text-sm text-text-secondary">
          Buat tagihan di luar shift untuk Virtual Account, E-Wallet deeplink, dan kartu online 3DS.
          Pesanan menunggu pembayaran dan stok/KDS dijalankan setelah pembayaran terkonfirmasi.
        </p>
      </div>
      <div class="text-right text-[11px] text-text-secondary">
        <p v-if="activeOutlet" class="font-semibold text-text-primary">
          {{ activeOutlet.code }} — {{ activeOutlet.name }}
        </p>
        <p>{{ canWrite ? 'Mode admin/manager: dapat membuat dan mengelola.' : isOutletInactive ? 'Outlet nonaktif: baca saja.' : 'Mode baca saja.' }}</p>
      </div>
    </header>

    <p
      v-if="store.errorMessage"
      role="alert"
      data-testid="payment-links-error"
      class="rounded-2xl border border-error/30 bg-error/5 p-3 text-xs font-semibold text-error"
    >
      {{ store.errorMessage }}
    </p>

    <section class="grid gap-3 sm:grid-cols-3" aria-label="Status channel pembayaran remote">
      <article
        v-for="method in (['va', 'ewallet', 'card_3ds'] as RemotePaymentMethod[])"
        :key="method"
        :data-testid="`channel-status-${method}`"
        class="rounded-3xl border border-custom-border bg-surface p-4"
      >
        <div class="flex items-center justify-between gap-2">
          <h2 class="text-sm font-black">{{ METHOD_LABELS[method] }}</h2>
          <span
            class="rounded-full px-2 py-0.5 text-[10px] font-bold"
            :class="store.channels?.[method]?.enabled ? 'bg-success/10 text-success' : 'bg-background text-text-secondary'"
          >
            {{ store.channels?.[method]?.enabled ? 'Aktif' : 'Nonaktif' }}
          </span>
        </div>
        <p class="mt-2 text-[11px] text-text-secondary">
          <template v-if="method === 'card_3ds'">Snap redirect + 3DS/FDS.</template>
          <template v-else>
            {{ store.channels?.[method]?.providers?.map((provider) => provider.label).join(', ') || 'Belum ada provider' }}
          </template>
        </p>
      </article>
    </section>

    <section
      v-if="latestIssued"
      data-testid="latest-issued-link"
      class="rounded-3xl border border-success/30 bg-success/10 p-5"
    >
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
          <p class="text-xs font-black text-success">Link pembayaran siap dibagikan</p>
          <p class="mt-1 text-[11px] text-text-secondary">
            Order {{ latestIssued.order?.order_number }} · {{ formatMoney(latestIssued.amount) }} · berlaku sampai {{ formatDateTime(latestIssued.expires_at) }}
          </p>
          <p class="mt-2 break-all font-mono text-xs font-bold text-text-primary" data-testid="latest-public-url">
            {{ latestIssued.public_url ?? latestIssued.url }}
          </p>
        </div>
        <div class="flex flex-wrap gap-2">
          <button
            type="button"
            data-testid="copy-latest-link"
            class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-surface"
            @click="copyIssuedUrl"
          >
            {{ copiedUrl ? 'Tersalin ✓' : 'Salin Link' }}
          </button>
          <a
            v-if="latestIssued.public_url ?? latestIssued.url"
            :href="latestIssued.public_url ?? latestIssued.url"
            target="_blank"
            rel="noopener noreferrer"
            data-testid="open-latest-link"
            class="rounded-xl border border-primary/30 bg-surface px-4 py-2 text-xs font-bold text-primary"
          >
            Buka Halaman
          </a>
          <button
            type="button"
            class="rounded-xl border border-custom-border bg-surface px-4 py-2 text-xs font-bold"
            @click="store.clearLatestIssued()"
          >
            Tutup
          </button>
        </div>
      </div>
    </section>

    <section class="space-y-4">
      <div class="flex flex-wrap items-end justify-between gap-3">
        <form class="flex flex-wrap items-end gap-3" @submit.prevent="applyFilters">
          <label class="text-[11px]">
            <span class="font-semibold">Status</span>
            <select
              v-model="filters.status"
              data-testid="link-filter-status"
              class="mt-1 block rounded-lg border border-custom-border bg-surface px-3 py-2"
            >
              <option value="">Semua</option>
              <option value="active">Aktif</option>
              <option value="paid">Lunas</option>
              <option value="expired">Kedaluwarsa</option>
              <option value="cancelled">Dibatalkan</option>
            </select>
          </label>
          <label class="text-[11px]">
            <span class="font-semibold">Cari pelanggan / order</span>
            <input
              v-model="filters.search"
              data-testid="link-filter-search"
              type="text"
              class="mt-1 block w-56 rounded-lg border border-custom-border bg-surface px-3 py-2"
              placeholder="Nama pelanggan / nomor order"
            />
          </label>
          <button type="submit" class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-surface">
            Terapkan
          </button>
        </form>

        <button
          v-if="canWrite"
          type="button"
          data-testid="create-payment-link-btn"
          class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-surface shadow-sm"
          @click="openCreate"
        >
          + Buat Link Pembayaran
        </button>
      </div>

      <div class="overflow-x-auto rounded-3xl border border-custom-border bg-surface">
        <table class="w-full min-w-[1050px] text-left text-[11px]">
          <thead class="border-b border-custom-border bg-background/60 text-[9px] uppercase text-text-secondary">
            <tr>
              <th class="px-4 py-2">Order / Pelanggan</th>
              <th class="px-4 py-2">Status</th>
              <th class="px-4 py-2 text-right">Nominal</th>
              <th class="px-4 py-2">Channel</th>
              <th class="px-4 py-2">Berlaku</th>
              <th class="px-4 py-2 text-right">Aksi</th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="!store.isLoading && store.links.length === 0">
              <td colspan="6" class="px-4 py-8 text-center text-text-secondary">
                Belum ada link pembayaran remote untuk outlet ini.
              </td>
            </tr>
            <tr
              v-for="link in store.links"
              :key="link.id"
              class="border-t border-custom-border/50"
              :data-testid="`payment-link-row-${link.id}`"
            >
              <td class="px-4 py-2">
                <p class="font-mono text-[10px] font-semibold">{{ link.order?.order_number ?? `Order #${link.order_id}` }}</p>
                <p class="text-[11px] text-text-secondary">{{ link.customer_label ?? 'Tanpa nama pelanggan' }}</p>
              </td>
              <td class="px-4 py-2">
                <span
                  class="rounded-full px-2 py-0.5 text-[10px] font-bold"
                  :class="STATUS_CLASSES[link.status]"
                >
                  {{ STATUS_LABELS[link.status] }}
                </span>
              </td>
              <td class="px-4 py-2 text-right tabular-nums font-semibold">{{ formatMoney(link.amount) }}</td>
              <td class="px-4 py-2">
                <div class="flex flex-wrap gap-1">
                  <span
                    v-for="channel in link.allowed_channels"
                    :key="channel"
                    class="rounded-full bg-background px-2 py-0.5 text-[9px] font-semibold"
                  >
                    {{ METHOD_LABELS[channel] ?? channel }}
                  </span>
                </div>
              </td>
              <td class="px-4 py-2">
                {{ formatDateTime(link.expires_at) }}
                <p v-if="link.paid_at" class="text-[10px] text-success">Lunas {{ formatDateTime(link.paid_at) }}</p>
              </td>
              <td class="px-4 py-2 text-right">
                <div class="flex flex-wrap justify-end gap-1">
                  <button
                    type="button"
                    class="rounded-lg border border-custom-border px-2 py-1 text-[10px] font-semibold"
                    :data-testid="`link-detail-${link.id}`"
                    @click="openDetail(link.id)"
                  >
                    Detail
                  </button>
                  <button
                    v-if="canWrite && link.can_reissue"
                    type="button"
                    class="rounded-lg bg-primary px-2 py-1 text-[10px] font-semibold text-surface"
                    :data-testid="`link-reissue-${link.id}`"
                    @click="reissueLink(link)"
                  >
                    Terbitkan Ulang
                  </button>
                  <button
                    v-if="canWrite && link.can_cancel"
                    type="button"
                    class="rounded-lg border border-error/30 bg-error/5 px-2 py-1 text-[10px] font-semibold text-error"
                    :data-testid="`link-cancel-${link.id}`"
                    @click="cancelLink(link)"
                  >
                    Batalkan
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <div class="flex items-center justify-between gap-3 text-[11px] text-text-secondary">
        <span>Total {{ store.pagination.total }} link · Halaman {{ store.pagination.current_page }} / {{ store.pagination.last_page }}</span>
        <div class="flex gap-2">
          <button
            type="button"
            class="rounded-lg border border-custom-border bg-surface px-3 py-1.5 font-semibold disabled:opacity-40"
            :disabled="store.pagination.current_page <= 1 || store.isLoading"
            @click="changePage(store.pagination.current_page - 1)"
          >
            Sebelumnya
          </button>
          <button
            type="button"
            class="rounded-lg border border-custom-border bg-surface px-3 py-1.5 font-semibold disabled:opacity-40"
            :disabled="store.pagination.current_page >= store.pagination.last_page || store.isLoading"
            @click="changePage(store.pagination.current_page + 1)"
          >
            Berikutnya
          </button>
        </div>
      </div>
    </section>

    <!-- CREATE FORM -->
    <div
      v-if="createOpen"
      class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-black/40 p-4 sm:p-8"
      role="dialog"
      aria-modal="true"
      aria-label="Buat link pembayaran remote"
    >
      <form
        data-testid="payment-link-form"
        class="w-full max-w-3xl space-y-4 rounded-3xl border border-custom-border bg-surface p-6 shadow-xl"
        @submit.prevent="submitCreate"
      >
        <div class="flex items-start justify-between gap-3">
          <div>
            <h2 class="text-lg font-black">Buat Link Pembayaran Remote</h2>
            <p class="mt-1 text-xs text-text-secondary">
              Pesanan dibuat dengan status menunggu pembayaran remote tanpa shift kasir.
            </p>
          </div>
          <button
            type="button"
            class="rounded-lg border border-custom-border px-3 py-1.5 text-xs font-semibold"
            @click="createOpen = false"
          >
            Tutup
          </button>
        </div>

        <div class="grid gap-3 md:grid-cols-2">
          <label class="text-[11px]">
            <span class="font-semibold">Sales channel</span>
            <select
              v-model="createForm.sales_channel_id"
              data-testid="link-form-sales-channel"
              class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-3 py-2"
            >
              <option :value="null" disabled>Pilih sales channel</option>
              <option
                v-for="channel in store.formSalesChannels"
                :key="channel.id"
                :value="channel.id"
              >
                {{ channel.name }} ({{ channel.code }})
              </option>
            </select>
            <span v-if="store.validationErrors.sales_channel_id" class="mt-1 block text-error">
              {{ store.validationErrors.sales_channel_id[0] }}
            </span>
          </label>

          <label class="text-[11px]">
            <span class="font-semibold">Nama pelanggan (opsional)</span>
            <input
              v-model="createForm.customer_label"
              data-testid="link-form-customer-label"
              type="text"
              maxlength="120"
              class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-3 py-2"
              placeholder="Contoh: Budi"
            />
          </label>
        </div>

        <div class="rounded-2xl border border-custom-border bg-background/40 p-4">
          <p class="text-xs font-bold">Item pesanan</p>
          <div class="mt-3 grid gap-2 md:grid-cols-[1fr_100px_auto]">
            <label class="text-[11px]">
              <span class="font-semibold">Varian produk</span>
              <select
                v-model="createForm.variant_id"
                data-testid="link-form-variant"
                class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-3 py-2"
              >
                <option :value="null" disabled>Pilih produk / varian</option>
                <option v-for="variant in store.formVariants" :key="variant.id" :value="variant.id">
                  {{ variant.product_name }} — {{ variant.name }} ({{ variant.sku }})
                </option>
              </select>
            </label>
            <label class="text-[11px]">
              <span class="font-semibold">Qty</span>
              <input
                v-model.number="createForm.quantity"
                type="number"
                min="1"
                max="999"
                class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-3 py-2"
              />
            </label>
            <button
              type="button"
              data-testid="link-form-add-item"
              class="self-end rounded-xl border border-primary/30 bg-primary/10 px-4 py-2 text-xs font-bold text-primary"
              @click="addDraftItem"
            >
              Tambah Item
            </button>
          </div>
          <p v-if="selectedVariant" class="mt-2 text-[10px] text-text-secondary">
            Varian terpilih: {{ selectedVariant.product_name }} / {{ selectedVariant.name }}
          </p>
          <ul v-if="draftItems.length > 0" class="mt-3 space-y-1.5">
            <li
              v-for="item in draftItems"
              :key="item.variant_id"
              class="flex items-center justify-between gap-2 rounded-xl bg-surface px-3 py-2 text-[11px]"
            >
              <span>{{ variantLabel(item.variant_id) }} × {{ item.quantity }}</span>
              <button
                type="button"
                class="text-[10px] font-bold text-error"
                @click="removeDraftItem(item.variant_id)"
              >
                Hapus
              </button>
            </li>
          </ul>
          <p v-else class="mt-3 text-[11px] text-text-secondary">Belum ada item ditambahkan.</p>
        </div>

        <div class="grid gap-3 md:grid-cols-3">
          <label class="text-[11px]">
            <span class="font-semibold">Fulfillment</span>
            <select
              v-model="createForm.fulfillment_mode"
              data-testid="link-form-fulfillment"
              class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-3 py-2"
            >
              <option value="preorder">Preorder (tahan KDS)</option>
              <option value="immediate">Langsung</option>
            </select>
          </label>
          <label class="text-[11px]">
            <span class="font-semibold">Berlaku (menit)</span>
            <input
              v-model.number="createForm.ttl_minutes"
              type="number"
              min="1"
              max="10080"
              class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-3 py-2"
            />
          </label>
          <label class="flex items-end gap-2 pb-2 text-[11px]">
            <input v-model="createForm.suppress_kds" type="checkbox" />
            <span class="font-semibold">Tahan tiket KDS sampai dilepas</span>
          </label>
        </div>

        <fieldset class="rounded-2xl border border-custom-border bg-background/40 p-4">
          <legend class="px-1 text-xs font-bold">Channel pembayaran yang diizinkan</legend>
          <div class="mt-2 flex flex-wrap gap-3">
            <label
              v-for="method in (['va', 'ewallet', 'card_3ds'] as RemotePaymentMethod[])"
              :key="method"
              class="flex items-center gap-2 text-[11px]"
              :class="store.channels?.[method]?.enabled ? '' : 'opacity-50'"
            >
              <input
                type="checkbox"
                :checked="createForm.allowed_channels.includes(method)"
                :disabled="!store.channels?.[method]?.enabled"
                @change="toggleChannel(method)"
              />
              <span class="font-semibold">{{ METHOD_LABELS[method] }}</span>
            </label>
          </div>
          <p v-if="store.enabledChannels.length === 0" class="mt-2 text-[11px] text-warning">
            Semua channel remote sedang nonaktif. Aktifkan feature flag channel terlebih dahulu.
          </p>
        </fieldset>

        <label class="block text-[11px]">
          <span class="font-semibold">Catatan pesanan (opsional)</span>
          <input
            v-model="createForm.customer_note"
            type="text"
            maxlength="255"
            class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-3 py-2"
          />
        </label>

        <div class="flex flex-wrap justify-end gap-2">
          <button
            type="button"
            class="rounded-xl border border-custom-border px-4 py-2 text-xs font-semibold"
            @click="createOpen = false"
          >
            Batal
          </button>
          <button
            type="submit"
            data-testid="payment-link-submit"
            :disabled="store.isSaving"
            class="rounded-xl bg-primary px-5 py-2 text-xs font-bold text-surface disabled:opacity-40"
          >
            {{ store.isSaving ? 'Menyimpan…' : 'Buat Link' }}
          </button>
        </div>
      </form>
    </div>

    <!-- DETAIL MODAL -->
    <div
      v-if="detailOpen"
      class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-black/40 p-4 sm:p-8"
      role="dialog"
      aria-modal="true"
      aria-label="Detail link pembayaran"
      @click.self="closeDetail"
    >
      <section
        data-testid="link-detail-modal"
        class="w-full max-w-3xl space-y-5 rounded-3xl border border-custom-border bg-surface p-6 shadow-xl"
      >
        <div class="flex items-start justify-between gap-3">
          <div>
            <h2 class="text-lg font-black">Detail Link Pembayaran</h2>
            <p class="mt-1 text-xs text-text-secondary">
              {{ selectedLink?.order?.order_number ?? 'Memuat…' }}
            </p>
          </div>
          <button
            type="button"
            class="rounded-lg border border-custom-border px-3 py-1.5 text-xs font-semibold"
            @click="closeDetail"
          >
            Tutup
          </button>
        </div>

        <p v-if="store.isDetailLoading" class="text-xs text-text-secondary">Memuat detail…</p>

        <template v-else-if="selectedLink">
          <div class="grid gap-3 rounded-2xl border border-custom-border bg-background/40 p-4 sm:grid-cols-2">
            <div>
              <p class="text-[10px] font-bold uppercase text-text-secondary">Status link</p>
              <span class="mt-1 inline-block rounded-full px-2.5 py-1 text-[10px] font-bold" :class="STATUS_CLASSES[selectedLink.status]">
                {{ STATUS_LABELS[selectedLink.status] }}
              </span>
            </div>
            <div>
              <p class="text-[10px] font-bold uppercase text-text-secondary">Nominal</p>
              <p class="mt-1 text-base font-black tabular-nums">{{ formatMoney(selectedLink.amount) }}</p>
            </div>
            <div>
              <p class="text-[10px] font-bold uppercase text-text-secondary">Order & status</p>
              <p class="mt-1 text-xs font-semibold">{{ selectedLink.order?.order_number }} · {{ selectedLink.order?.status }}</p>
            </div>
            <div>
              <p class="text-[10px] font-bold uppercase text-text-secondary">Berlaku sampai</p>
              <p class="mt-1 text-xs font-semibold">{{ formatDateTime(selectedLink.expires_at) }}</p>
            </div>
            <div>
              <p class="text-[10px] font-bold uppercase text-text-secondary">Stok</p>
              <p class="mt-1 text-xs font-semibold">{{ selectedLink.order?.inventory_deduction_status ?? '—' }} · review {{ selectedLink.order?.sync_review_status ?? '—' }}</p>
            </div>
            <div>
              <p class="text-[10px] font-bold uppercase text-text-secondary">KDS</p>
              <p class="mt-1 text-xs font-semibold">
                {{ selectedLink.order?.suppress_kds ? (selectedLink.order?.kds_released_at ? 'Dilepas' : 'Ditahan') : 'Langsung' }}
              </p>
            </div>
          </div>

          <div v-if="selectedLink.order?.items?.length" class="rounded-2xl border border-custom-border p-4">
            <p class="text-xs font-bold">Item pesanan</p>
            <ul class="mt-2 space-y-1 text-[11px]">
              <li v-for="item in selectedLink.order.items" :key="item.id" class="flex justify-between gap-3">
                <span>{{ item.product_name }} — {{ item.variant_name }} ({{ item.sku }}) × {{ item.quantity }}</span>
                <span class="tabular-nums">{{ formatMoney(item.line_subtotal) }}</span>
              </li>
            </ul>
          </div>

          <div class="rounded-2xl border border-custom-border p-4">
            <p class="text-xs font-bold">Transaksi pembayaran</p>
            <div v-if="!selectedLink.intents?.length" class="mt-2 text-[11px] text-text-secondary">Belum ada sesi pembayaran.</div>
            <div v-else class="mt-2 space-y-2">
              <article
                v-for="intent in selectedLink.intents"
                :key="intent.uuid"
                class="rounded-xl bg-background/60 p-3 text-[11px]"
              >
                <div class="flex flex-wrap items-center justify-between gap-2">
                  <p class="font-mono text-[10px]">{{ intent.merchant_order_id }}</p>
                  <span class="rounded-full bg-surface px-2 py-0.5 text-[10px] font-bold">{{ intent.status }}</span>
                </div>
                <p class="mt-1 text-text-secondary">
                  {{ intent.payment_method }} · {{ intent.channel_provider ?? intent.provider }} · {{ formatMoney(intent.amount) }}
                  <span v-if="intent.fraud_status"> · FDS {{ intent.fraud_status }}</span>
                  <span v-if="intent.dispute_status && intent.dispute_status !== 'none'"> · Dispute {{ intent.dispute_status }}</span>
                </p>
                <p v-if="intent.masked_card" class="mt-1">{{ intent.masked_card }} {{ intent.card_type }} {{ intent.card_bank }}</p>
              </article>
            </div>
          </div>

          <div v-if="selectedLink.events?.length" class="rounded-2xl border border-custom-border p-4">
            <p class="text-xs font-bold">Audit event</p>
            <ul class="mt-2 space-y-1.5 text-[11px]">
              <li v-for="event in selectedLink.events" :key="event.id" class="flex flex-wrap justify-between gap-2">
                <span class="font-mono text-[10px]">{{ event.event_type }}</span>
                <span class="text-text-secondary">{{ formatDateTime(event.created_at) }}</span>
              </li>
            </ul>
          </div>

          <div v-if="canWrite" class="space-y-3 rounded-2xl border border-custom-border bg-background/40 p-4">
            <div v-if="selectedLink.order?.inventory_deduction_status === 'deferred'" class="flex flex-wrap items-center justify-between gap-2">
              <p class="text-[11px] text-warning">Pengurangan stok tertunda (SAVEPOINT). Retry setelah stok mencukupi.</p>
              <button
                type="button"
                data-testid="retry-stock-btn"
                :disabled="store.isSaving"
                class="rounded-xl bg-primary px-3 py-1.5 text-[11px] font-bold text-surface disabled:opacity-40"
                @click="selectedLink && retryStock(selectedLink.order_id)"
              >
                Retry Stok
              </button>
            </div>
            <div v-if="selectedLink.order?.suppress_kds && selectedLink.order?.kds_released_at === null && selectedLink.order?.status === 'completed'" class="flex flex-wrap items-center justify-between gap-2">
              <p class="text-[11px] text-text-secondary">Tiket KDS ditahan untuk pesanan remote ini.</p>
              <button
                type="button"
                data-testid="release-kds-btn"
                :disabled="store.isSaving"
                class="rounded-xl bg-primary px-3 py-1.5 text-[11px] font-bold text-surface disabled:opacity-40"
                @click="selectedLink && releaseKds(selectedLink.order_id)"
              >
                Lepas Tiket KDS
              </button>
            </div>
            <div v-if="selectedLink.can_cancel" class="flex flex-wrap items-end gap-2">
              <label class="flex-1 text-[11px]">
                <span class="font-semibold">Alasan pembatalan</span>
                <input v-model="cancelReason" type="text" maxlength="255" class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-3 py-2" />
              </label>
              <button
                type="button"
                data-testid="cancel-link-detail-btn"
                :disabled="store.isSaving"
                class="rounded-xl border border-error/30 bg-error/5 px-4 py-2 text-xs font-bold text-error disabled:opacity-40"
                @click="cancelSelectedLink"
              >
                Batalkan Link
              </button>
            </div>
            <div v-if="selectedLink.can_reissue" class="flex justify-end">
              <button
                type="button"
                data-testid="reissue-link-detail-btn"
                :disabled="store.isSaving"
                class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-surface disabled:opacity-40"
                @click="reissueLink(selectedLink)"
              >
                Terbitkan Ulang Link
              </button>
            </div>
          </div>
        </template>
      </section>
    </div>
  </div>
</template>
