import { defineStore } from 'pinia';
import { computed, ref } from 'vue';
import { catalogApi } from '@/features/cashier/api/catalogApi';
import { useOfflineStore } from '@/features/offline/stores/offlineStore';
import { getErrorMessage, isApiError } from '@shared/utils/getErrorMessage';
import type {
  PosCatalogCategory,
  PosCatalogFilters,
  PosCatalogMeta,
  PosCatalogProduct,
  PosChannel,
} from '@shared/types/posCatalog';

interface CachedPage {
  products: PosCatalogProduct[];
  meta: PosCatalogMeta;
}

const ACTIVE_CHANNEL_STORAGE_KEY = 'selarasa-pos-active-channel';

/**
 * POS catalog state, cached per channel/category/search/page.
 *
 * Cache is cleared on logout, shift change and manual refresh; the store never
 * polls. When the device is offline (or the catalog request fails with a
 * network error) it falls back to the zero-cost bootstrap snapshot stored in
 * IndexedDB so the cashier can keep selling.
 */
export const useCatalogStore = defineStore('catalog', () => {
  const offline = useOfflineStore();
  const channels = ref<PosChannel[]>([]);
  const categories = ref<PosCatalogCategory[]>([]);
  const activeChannelId = ref<number | null>(null);

  const products = ref<PosCatalogProduct[]>([]);
  const meta = ref<PosCatalogMeta | null>(null);

  const isLoading = ref(false);
  const errorMessage = ref<string | null>(null);
  const errorStatus = ref<number | null>(null);

  const lastUpdatedAt = ref<string | null>(null);

  const cache = new Map<string, CachedPage>();

  const activeChannel = computed(
    () => channels.value.find((channel) => channel.id === activeChannelId.value) ?? null,
  );

  const hasMore = computed(
    () => meta.value !== null && meta.value.current_page < meta.value.last_page,
  );

  const clearErrors = (): void => {
    errorMessage.value = null;
    errorStatus.value = null;
  };

  const handleError = (error: unknown, fallback: string): void => {
    errorStatus.value = isApiError(error) ? error.response?.status ?? null : null;
    errorMessage.value = getErrorMessage(error, fallback);
  };

  const isNetworkFailure = (error: unknown): boolean => {
    if (isApiError(error)) {
      return error.response?.status === undefined;
    }

    return !(error instanceof Error && error.message.includes('status'));
  };

  const storedChannelId = (): number | null => {
    try {
      const raw = localStorage.getItem(ACTIVE_CHANNEL_STORAGE_KEY);
      if (raw === null) return null;
      const parsed = Number(raw);
      return Number.isFinite(parsed) && parsed > 0 ? parsed : null;
    } catch {
      return null;
    }
  };

  const offlineChannels = (): PosChannel[] => {
    const snapshot = offline.bootstrap;
    if (snapshot === null) return [];

    return snapshot.channels.map((channel, index) => ({
      id: channel.id,
      code: channel.code,
      name: channel.name,
      is_default: index === 0,
    }));
  };

  const loadOfflineChannels = (): boolean => {
    const offlineList = offlineChannels();
    if (offlineList.length === 0) return false;

    channels.value = offlineList;
    const stored = storedChannelId();
    const candidate = activeChannelId.value ?? stored;

    if (candidate !== null && offlineList.some((channel) => channel.id === candidate)) {
      activeChannelId.value = candidate;
    } else {
      activeChannelId.value = offlineList[0]?.id ?? null;
    }

    return true;
  };

  const offlineBundle = (channelId: number | null) => {
    const snapshot = offline.bootstrap;
    if (snapshot === null) return null;

    if (channelId !== null && snapshot.catalogs[String(channelId)] !== undefined) {
      return snapshot.catalogs[String(channelId)];
    }

    return { products: snapshot.products, categories: snapshot.categories };
  };

  const loadOfflineCategories = (): boolean => {
    const bundle = offlineBundle(activeChannelId.value);
    if (bundle === undefined || bundle === null) return false;

    categories.value = bundle.categories;
    return true;
  };

  const offlineMeta = (total: number): PosCatalogMeta => {
    const channel = activeChannel.value;
    return {
      current_page: 1,
      last_page: 1,
      per_page: Math.max(1, total),
      total,
      channel: {
        id: channel?.id ?? activeChannelId.value ?? 0,
        code: channel?.code ?? '',
        name: channel?.name ?? '',
      },
      generated_at: offline.catalogCache?.cached_at ?? new Date().toISOString(),
    };
  };

  const loadOfflineProducts = (filters: PosCatalogFilters): boolean => {
    const bundle = offlineBundle(filters.channel_id ?? activeChannelId.value);
    if (bundle === undefined || bundle === null) return false;

    const search = (filters.search ?? '').trim().toLowerCase();
    const categoryId = filters.category_id ?? null;
    const filtered = bundle.products.filter((product) => {
      if (categoryId !== null && product.category?.id !== categoryId) return false;
      if (search === '') return true;

      return (
        product.name.toLowerCase().includes(search) ||
        product.variants.some(
          (variant) =>
            variant.name.toLowerCase().includes(search) ||
            variant.sku.toLowerCase().includes(search),
        )
      );
    });

    products.value = filtered;
    meta.value = offlineMeta(filtered.length);
    lastUpdatedAt.value = meta.value.generated_at;
    cache.set(cacheKey(filters), { products: filtered, meta: meta.value });

    return true;
  };

  const cacheKey = (filters: PosCatalogFilters): string =>
    [
      filters.channel_id ?? '',
      filters.category_id ?? '',
      filters.search ?? '',
      filters.page ?? 1,
    ].join('|');

  const loadChannels = async (): Promise<void> => {
    if (offline.isOffline && loadOfflineChannels()) {
      clearErrors();
      return;
    }

    isLoading.value = true;
    clearErrors();

    try {
      const response = await catalogApi.getChannels();
      channels.value = response.data.data as PosChannel[];

      if (activeChannelId.value === null) {
        const stored = storedChannelId();
        const storedChannel = channels.value.find((channel) => channel.id === stored);
        activeChannelId.value =
          storedChannel?.id ??
          channels.value.find((channel) => channel.is_default)?.id ??
          channels.value[0]?.id ??
          null;
      }
    } catch (error: unknown) {
      if ((offline.isOffline || isNetworkFailure(error)) && loadOfflineChannels()) {
        clearErrors();
      } else {
        handleError(error, 'Failed to load sales channels.');
      }
    } finally {
      isLoading.value = false;
    }
  };

  const loadCategories = async (): Promise<void> => {
    if (offline.isOffline && loadOfflineCategories()) {
      clearErrors();
      return;
    }

    clearErrors();

    try {
      const response = await catalogApi.getCategories(
        activeChannelId.value !== null ? { channel_id: activeChannelId.value } : {},
      );
      categories.value = response.data.data as PosCatalogCategory[];
    } catch (error: unknown) {
      if ((offline.isOffline || isNetworkFailure(error)) && loadOfflineCategories()) {
        clearErrors();
      } else {
        handleError(error, 'Failed to load categories.');
      }
    }
  };

  const loadProducts = async (filters: PosCatalogFilters = {}, force = false): Promise<void> => {
    if (offline.isOffline && loadOfflineProducts(filters)) {
      clearErrors();
      return;
    }

    const key = cacheKey(filters);
    const cached = cache.get(key);

    if (!force && cached !== undefined) {
      products.value = cached.products;
      meta.value = cached.meta;
      lastUpdatedAt.value = cached.meta.generated_at;

      return;
    }

    isLoading.value = true;
    clearErrors();

    try {
      const response = await catalogApi.getProducts(filters);
      products.value = response.data.data as PosCatalogProduct[];
      meta.value = response.data.meta as PosCatalogMeta;
      lastUpdatedAt.value = meta.value.generated_at;

      cache.set(key, { products: products.value, meta: meta.value });
    } catch (error: unknown) {
      if ((offline.isOffline || isNetworkFailure(error)) && loadOfflineProducts(filters)) {
        clearErrors();
      } else {
        handleError(error, 'Failed to load the catalog.');
      }
    } finally {
      isLoading.value = false;
    }
  };

  const appendPage = async (filters: PosCatalogFilters): Promise<void> => {
    if (offline.isOffline) {
      loadOfflineProducts(filters);
      return;
    }

    isLoading.value = true;
    clearErrors();

    try {
      const response = await catalogApi.getProducts(filters);
      const next = response.data.data as PosCatalogProduct[];

      products.value = [...products.value, ...next];
      meta.value = response.data.meta as PosCatalogMeta;
      cache.set(cacheKey(filters), { products: products.value, meta: meta.value });
    } catch (error: unknown) {
      if (isNetworkFailure(error) && loadOfflineProducts(filters)) {
        clearErrors();
      } else {
        handleError(error, 'Failed to load more products.');
      }
    } finally {
      isLoading.value = false;
    }
  };

  /** Logout, shift change or manual refresh. */
  const clear = (): void => {
    cache.clear();
    products.value = [];
    meta.value = null;
    lastUpdatedAt.value = null;
    clearErrors();
  };

  return {
    channels,
    categories,
    activeChannelId,
    activeChannel,
    products,
    meta,
    isLoading,
    errorMessage,
    errorStatus,
    lastUpdatedAt,
    hasMore,
    loadChannels,
    loadCategories,
    loadProducts,
    appendPage,
    clear,
  };
});
