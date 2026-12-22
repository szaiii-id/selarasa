import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { catalogApi } from '../../api/catalogApi';
import { useCatalogStore } from '../catalogStore';

vi.mock('../../api/catalogApi', () => ({
  catalogApi: {
    getChannels: vi.fn(),
    getCategories: vi.fn(),
    getProducts: vi.fn(),
  },
}));

const meta = (overrides: Record<string, unknown> = {}) => ({
  current_page: 1,
  last_page: 2,
  per_page: 20,
  total: 1,
  channel: { id: 2, code: 'gofood', name: 'GoFood' },
  generated_at: '2026-12-22T10:00:00+00:00',
  ...overrides,
});

beforeEach(() => {
  setActivePinia(createPinia());
  vi.clearAllMocks();
});

describe('useCatalogStore', () => {
  it('selects the default channel after loading channels', async () => {
    vi.mocked(catalogApi.getChannels).mockResolvedValue({
      data: {
        data: [
          { id: 1, code: 'dine_in', name: 'Dine In', is_default: false },
          { id: 2, code: 'gofood', name: 'GoFood', is_default: true },
        ],
      },
    } as never);

    const store = useCatalogStore();
    await store.loadChannels();

    expect(store.activeChannelId).toBe(2);
    expect(store.activeChannel?.code).toBe('gofood');
  });

  it('caches a page by its full key and refetches on force', async () => {
    vi.mocked(catalogApi.getProducts).mockResolvedValue({
      data: { data: [{ id: 1, name: 'Latte', category: null, image_url: null, variants: [] }], meta: meta() },
    } as never);

    const store = useCatalogStore();
    const filters = { channel_id: 2, category_id: 3, search: 'lat', page: 1 };

    await store.loadProducts(filters);
    await store.loadProducts(filters);
    expect(catalogApi.getProducts).toHaveBeenCalledTimes(1);

    await store.loadProducts(filters, true);
    expect(catalogApi.getProducts).toHaveBeenCalledTimes(2);
    expect(store.lastUpdatedAt).toBe('2026-12-22T10:00:00+00:00');
  });

  it('drops the cache on clear', async () => {
    vi.mocked(catalogApi.getProducts).mockResolvedValue({
      data: { data: [], meta: meta() },
    } as never);

    const store = useCatalogStore();
    await store.loadProducts({ channel_id: 2 });
    store.clear();
    await store.loadProducts({ channel_id: 2 });

    expect(catalogApi.getProducts).toHaveBeenCalledTimes(2);
    expect(store.products).toHaveLength(0);
  });

  it('maps a missing shift to a 409 status', async () => {
    vi.mocked(catalogApi.getProducts).mockRejectedValue({
      response: { status: 409, data: { message: 'No open shift session.' } },
    });

    const store = useCatalogStore();
    await store.loadProducts({});

    expect(store.errorStatus).toBe(409);
    expect(store.errorMessage).toBe('No open shift session.');
  });

  it('appends the next page', async () => {
    vi.mocked(catalogApi.getProducts)
      .mockResolvedValueOnce({
        data: { data: [{ id: 1, name: 'A', category: null, image_url: null, variants: [] }], meta: meta({ current_page: 1 }) },
      } as never)
      .mockResolvedValueOnce({
        data: { data: [{ id: 2, name: 'B', category: null, image_url: null, variants: [] }], meta: meta({ current_page: 2, last_page: 2 }) },
      } as never);

    const store = useCatalogStore();
    await store.loadProducts({ channel_id: 2, page: 1 });
    await store.appendPage({ channel_id: 2, page: 2 });

    expect(store.products.map((product) => product.id)).toEqual([1, 2]);
    expect(store.hasMore).toBe(false);
  });
});
