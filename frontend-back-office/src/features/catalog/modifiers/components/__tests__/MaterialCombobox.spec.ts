// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { nextTick } from 'vue';
import MaterialCombobox from '../MaterialCombobox.vue';
import { modifierApi } from '@/features/catalog/modifiers/api/modifierApi';
import { useModifierSimulationStore } from '@/features/catalog/modifiers/stores/modifierSimulationStore';

vi.mock('@/features/catalog/modifiers/api/modifierApi', () => ({
  modifierApi: {
    getMaterials: vi.fn(),
    getUnits: vi.fn(),
    getProducts: vi.fn(),
  },
}));

const material = (
  id: number,
  name: string,
  overrides: Record<string, unknown> = {},
) => ({
  id,
  name,
  sku: `RM-${id}`,
  base_unit_id: 1,
  is_active: true,
  is_deleted: false,
  base_unit: { id: 1, code: 'G', name: 'Gram' },
  ...overrides,
});

describe('MaterialCombobox.vue', () => {
  let pinia: ReturnType<typeof createPinia>;

  beforeEach(() => {
    vi.useFakeTimers();
    pinia = createPinia();
    setActivePinia(pinia);
    vi.clearAllMocks();
  });

  afterEach(() => {
    vi.useRealTimers();
  });

  const mountCombobox = (modelValue: number | '' = '') =>
    mount(MaterialCombobox, {
      props: { modelValue, comboLabel: 'Target material' },
      global: { plugins: [pinia] },
    });

  it('debounces server search, passes sort/per_page and renders badges + load more', async () => {
    vi.mocked(modifierApi.getMaterials).mockResolvedValue({
      data: {
        data: [
          material(10, 'Bahan Nonaktif', { is_active: false }),
          material(11, 'Bahan Terhapus', { is_deleted: true }),
        ],
        meta: { current_page: 1, last_page: 2 },
      },
    } as never);

    const wrapper = mountCombobox();
    const input = wrapper.find('input[aria-label="Target material"]');

    await input.trigger('focus');
    await flushPromises();
    vi.mocked(modifierApi.getMaterials).mockClear();

    await input.setValue('Bahan');
    expect(modifierApi.getMaterials).not.toHaveBeenCalled();

    await vi.advanceTimersByTimeAsync(280);
    await flushPromises();

    expect(modifierApi.getMaterials).toHaveBeenCalledWith(
      expect.objectContaining({ search: 'Bahan', sort: 'name_asc', per_page: 15, page: 1 }),
      expect.objectContaining({ signal: expect.any(AbortSignal) }),
    );
    expect(wrapper.text()).toContain('Bahan Nonaktif');
    expect(wrapper.text()).toContain('Nonaktif');
    expect(wrapper.text()).toContain('Terhapus');

    vi.mocked(modifierApi.getMaterials).mockResolvedValueOnce({
      data: {
        data: [material(12, 'Bahan Halaman Dua')],
        meta: { current_page: 2, last_page: 2 },
      },
    } as never);

    const loadMore = wrapper.findAll('button').find((button) => button.text() === 'Load more');
    await loadMore!.trigger('mousedown');
    await flushPromises();

    expect(modifierApi.getMaterials).toHaveBeenLastCalledWith(
      expect.objectContaining({ page: 2 }),
      expect.any(Object),
    );
    expect(wrapper.text()).toContain('Bahan Halaman Dua');
  });

  it('resolves an existing rule label through ids[] and shows deleted badge', async () => {
    vi.mocked(modifierApi.getMaterials).mockResolvedValueOnce({
      data: {
        data: [material(99, 'Bahan Lama', { is_deleted: true })],
        meta: { current_page: 1, last_page: 1 },
      },
    } as never);

    const wrapper = mountCombobox(99);
    await flushPromises();
    await nextTick();

    expect(modifierApi.getMaterials).toHaveBeenCalledWith(
      expect.objectContaining({ ids: [99], sort: 'name_asc' }),
    );
    expect(wrapper.find<HTMLInputElement>('input[aria-label="Target material"]').element.value)
      .toContain('Bahan Lama');
  });

  it('shows an error with retry when search fails and aborts stale requests', async () => {
    const signals: AbortSignal[] = [];

    vi.mocked(modifierApi.getMaterials).mockRejectedValueOnce(new Error('network down'));
    const wrapper = mountCombobox();
    const input = wrapper.find('input[aria-label="Target material"]');
    await input.trigger('focus');
    await flushPromises();
    expect(wrapper.text()).toContain('Coba lagi');

    vi.mocked(modifierApi.getMaterials).mockImplementation(((
      _params: unknown,
      config?: { signal?: AbortSignal },
    ) => {
      if (config?.signal) signals.push(config.signal);
      return new Promise(() => undefined);
    }) as never);

    const store = useModifierSimulationStore();
    void store.searchMaterials('a');
    void store.searchMaterials('b');

    expect(signals).toHaveLength(2);
    expect(signals[0]?.aborted).toBe(true);
    expect(signals[1]?.aborted).toBe(false);
  });
});
