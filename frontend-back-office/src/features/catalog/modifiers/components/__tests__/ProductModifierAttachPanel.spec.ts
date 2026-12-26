// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import ProductModifierAttachPanel from '../ProductModifierAttachPanel.vue';
import { modifierApi } from '@/features/catalog/modifiers/api/modifierApi';

vi.mock('@/features/catalog/modifiers/api/modifierApi', () => ({
  modifierApi: {
    getProducts: vi.fn(),
    getGroups: vi.fn(),
    getProductAttachments: vi.fn(),
    updateProductAttachments: vi.fn(),
  },
}));

const products = [
  { id: 1, name: 'Latte', sku: 'LAT', stock_mode: 'recipe' },
  { id: 2, name: 'Teh', sku: 'TEH', stock_mode: 'direct' },
];

const groups = [
  {
    id: 10,
    name: 'Pilihan Susu',
    selection_type: 'multiple' as const,
    min_select: 0,
    max_select: 2,
    sort_order: 0,
    is_active: true,
    version: 0,
    options_count: 2,
    created_at: null,
    updated_at: null,
  },
  {
    id: 11,
    name: 'Lainnya',
    selection_type: 'multiple' as const,
    min_select: 0,
    max_select: 2,
    sort_order: 0,
    is_active: true,
    version: 0,
    options_count: 2,
    created_at: null,
    updated_at: null,
  },
];

const attachment = {
  modifier_group_id: 10,
  name: 'Pilihan Susu',
  selection_type: 'multiple' as const,
  min_select: 0,
  max_select: 2,
  is_active: true,
  min_select_override: 1,
  max_select_override: 2,
  effective_min_select: 1,
  effective_max_select: 2,
  options_count: 2,
  sort_order: 0,
};

const deferred = <T,>() => {
  let resolve!: (value: T) => void;
  const promise = new Promise<T>((res) => {
    resolve = res;
  });
  return { promise, resolve };
};

const mountPanel = async () => {
  const pinia = createPinia();
  setActivePinia(pinia);
  const wrapper = mount(ProductModifierAttachPanel, {
    props: { canWrite: true },
    global: { plugins: [pinia] },
  });
  await flushPromises();
  return wrapper;
};

beforeEach(() => {
  vi.clearAllMocks();
  vi.mocked(modifierApi.getProducts).mockResolvedValue({ data: { data: products } } as never);
  vi.mocked(modifierApi.getGroups).mockResolvedValue({ data: { data: groups } } as never);
});

describe('ProductModifierAttachPanel', () => {
  it('keeps the form hidden until attachments load so an in-flight empty response cannot wipe new rows', async () => {
    const request = deferred<{ data: { data: typeof attachment[] } }>();
    vi.mocked(modifierApi.getProductAttachments).mockReturnValue(request.promise as never);

    const wrapper = await mountPanel();
    await wrapper.find('#modifier-product').setValue('1');
    await flushPromises();

    expect(wrapper.text()).toContain('Loading modifier groups...');
    expect(wrapper.find('button:contains("Add")').exists()).toBe(false);

    request.resolve({ data: { data: [attachment] } });
    await flushPromises();

    expect(wrapper.text()).toContain('effective 1 / 2');
    expect(wrapper.find('input[type="number"]').element).toBeTruthy();
  });

  it('ignores a stale attachment response when the selected product changes', async () => {
    const first = deferred<{ data: { data: typeof attachment[] } }>();
    const second = deferred<{ data: { data: typeof attachment[] } }>();
    vi.mocked(modifierApi.getProductAttachments)
      .mockReturnValueOnce(first.promise as never)
      .mockReturnValueOnce(second.promise as never);

    const wrapper = await mountPanel();
    await wrapper.find('#modifier-product').setValue('1');
    await flushPromises();
    await wrapper.find('#modifier-product').setValue('2');
    await flushPromises();

    const other = { ...attachment, modifier_group_id: 11, name: 'Lainnya', min_select_override: 0 };
    second.resolve({ data: { data: [other] } });
    await flushPromises();
    expect(wrapper.text()).toContain('Lainnya');
    expect(wrapper.text()).toContain('effective 0 / 2');

    first.resolve({ data: { data: [attachment] } });
    await flushPromises();
    expect(wrapper.find('li').text()).toContain('Lainnya');
    expect(wrapper.find('li').text()).not.toContain('Pilihan Susu');
    expect(wrapper.find('li').text()).not.toContain('effective 1 / 2');
  });
});
