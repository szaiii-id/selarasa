import { defineStore } from 'pinia';
import { computed, ref } from 'vue';
import { catalogApi } from '@/features/cashier/api/catalogApi';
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

/**
 * POS catalog state, cached per channel/category/search/page.
 *
 * Cache is cleared on logout, shift change and manual refresh; the store never
 * polls. A 409 means no open shift, so the page can route back to the shift
 * screen.
 */
export const useCatalogStore = defineStore('catalog', () => {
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

  const cacheKey = (filters: PosCatalogFilters): string =>
    [
      filters.channel_id ?? '',
      filters.category_id ?? '',
      filters.search ?? '',
      filters.page ?? 1,
    ].join('|');

  const loadChannels = async (): Promise<void> => {
    isLoading.value = true;
    clearErrors();

    try {
      const response = await catalogApi.getChannels();
      channels.value = response.data.data as PosChannel[];

      if (activeChannelId.value === null) {
        activeChannelId.value =
          channels.value.find((channel) => channel.is_default)?.id ?? channels.value[0]?.id ?? null;
      }
    } catch (error: unknown) {
      handleError(error, 'Failed to load sales channels.');
    } finally {
      isLoading.value = false;
    }
  };

  const loadCategories = async (): Promise<void> => {
    clearErrors();

    try {
      const response = await catalogApi.getCategories(
        activeChannelId.value !== null ? { channel_id: activeChannelId.value } : {},
      );
      categories.value = response.data.data as PosCatalogCategory[];
    } catch (error: unknown) {
      handleError(error, 'Failed to load categories.');
    }
  };

  const loadProducts = async (filters: PosCatalogFilters = {}, force = false): Promise<void> => {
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
      handleError(error, 'Failed to load the catalog.');
    } finally {
      isLoading.value = false;
    }
  };

  const appendPage = async (filters: PosCatalogFilters): Promise<void> => {
    isLoading.value = true;
    clearErrors();

    try {
      const response = await catalogApi.getProducts(filters);
      const next = response.data.data as PosCatalogProduct[];

      products.value = [...products.value, ...next];
      meta.value = response.data.meta as PosCatalogMeta;
      cache.set(cacheKey(filters), { products: products.value, meta: meta.value });
    } catch (error: unknown) {
      handleError(error, 'Failed to load more products.');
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
