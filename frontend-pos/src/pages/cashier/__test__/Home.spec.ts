// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import Home from '@/pages/cashier/Home.vue';
import { catalogApi } from '@/features/cashier/api/catalogApi';
import { useCartStore } from '@/features/cashier/stores/cartStore';

vi.mock('@/features/cashier/api/catalogApi', () => ({
  catalogApi: {
    getChannels: vi.fn(),
    getCategories: vi.fn(),
    getProducts: vi.fn(),
  },
}));

const flush = () => new Promise((resolve) => setTimeout(resolve, 0));

const product = (overrides: Record<string, unknown> = {}) => ({
  id: 1,
  name: 'Latte',
  category: null,
  image_url: null,
  variants: [
    {
      id: 10,
      name: 'Large',
      sku: 'LAT-L',
      price: '35000.00',
      status: 'available',
      is_orderable: true,
      blocking_reason: null,
      blocking_group_ids: [],
      modifier_groups: [],
    },
  ],
  ...overrides,
});

beforeEach(() => {
  setActivePinia(createPinia());
  vi.clearAllMocks();

  vi.mocked(catalogApi.getChannels).mockResolvedValue({
    data: {
      data: [
        { id: 1, code: 'dine_in', name: 'Dine In', is_default: true },
        { id: 2, code: 'gofood', name: 'GoFood', is_default: false },
      ],
    },
  } as never);
  vi.mocked(catalogApi.getCategories).mockResolvedValue({ data: { data: [] } } as never);
  vi.mocked(catalogApi.getProducts).mockResolvedValue({
    data: {
      data: [product()],
      meta: {
        current_page: 1,
        last_page: 1,
        per_page: 20,
        total: 1,
        channel: { id: 1, code: 'dine_in', name: 'Dine In' },
        generated_at: '2026-12-22T10:00:00+00:00',
      },
    },
  } as never);
});

const mountHome = async () => {
  const wrapper = mount(Home);
  await flush();
  await flush();

  return wrapper;
};

describe('Home POS catalog', () => {
  it('renders variants from the catalog with the channel price', async () => {
    const wrapper = await mountHome();

    expect(wrapper.text()).toContain('Latte');
    expect(wrapper.text()).toContain('Large');
    expect(wrapper.text()).toContain('Rp 35.000');
  });

  it('adds a variant without modifiers to the cart', async () => {
    const wrapper = await mountHome();
    const cart = useCartStore();

    const card = wrapper.findAll('button').find((button) => button.text().includes('Latte'));
    await card!.trigger('click');

    expect(cart.lines).toHaveLength(1);
    expect(cart.lines[0]!.unitPrice).toBe('35000.00');
  });

  it('renders a lazy 4:3 product image when image_url is available', async () => {
    const imageUrl = 'http://localhost/storage/products/latte.jpg';
    vi.mocked(catalogApi.getProducts).mockResolvedValue({
      data: {
        data: [product({ image_url: imageUrl })],
        meta: {
          current_page: 1,
          last_page: 1,
          per_page: 20,
          total: 1,
          channel: { id: 1, code: 'dine_in', name: 'Dine In' },
          generated_at: '2026-12-22T10:00:00+00:00',
        },
      },
    } as never);

    const wrapper = await mountHome();
    const frame = wrapper.get('[data-testid="product-image-frame"]');
    const image = wrapper.get('[data-testid="product-image"]');

    expect(frame.classes()).toContain('aspect-[4/3]');
    expect(image.attributes('src')).toBe(imageUrl);
    expect(image.attributes('alt')).toBe('Latte');
    expect(image.attributes('loading')).toBe('lazy');
    expect(image.attributes('decoding')).toBe('async');
    expect(wrapper.find('[data-testid="product-image-fallback"]').exists()).toBe(false);
  });

  it('renders a stable 4:3 fallback when image_url is null', async () => {
    const wrapper = await mountHome();
    const frame = wrapper.get('[data-testid="product-image-frame"]');
    const fallback = wrapper.get('[data-testid="product-image-fallback"]');

    expect(frame.classes()).toContain('aspect-[4/3]');
    expect(fallback.text()).toContain('LA');
    expect(wrapper.find('[data-testid="product-image"]').exists()).toBe(false);
  });

  it('switches to the fallback on image error and keeps the card clickable', async () => {
    const imageUrl = 'http://localhost/storage/products/latte.jpg';
    vi.mocked(catalogApi.getProducts).mockResolvedValue({
      data: {
        data: [product({ image_url: imageUrl })],
        meta: {
          current_page: 1,
          last_page: 1,
          per_page: 20,
          total: 1,
          channel: { id: 1, code: 'dine_in', name: 'Dine In' },
          generated_at: '2026-12-22T10:00:00+00:00',
        },
      },
    } as never);

    const wrapper = await mountHome();
    const cart = useCartStore();

    await wrapper.get('[data-testid="product-image"]').trigger('error');
    await wrapper.vm.$nextTick();

    expect(wrapper.find('[data-testid="product-image"]').exists()).toBe(false);
    expect(wrapper.findAll('[data-testid="product-image-fallback"]')).toHaveLength(1);

    await wrapper.get('[data-testid="product-card"]').trigger('click');

    expect(cart.lines).toHaveLength(1);
    expect(cart.lines[0]!.productName).toBe('Latte');
  });

  it('never switches channel silently with a filled cart', async () => {
    const wrapper = await mountHome();
    const cart = useCartStore();
    cart.add(product() as never, product().variants[0] as never);

    await wrapper.find('#pos-channel').setValue('2');

    expect(wrapper.text()).toContain('Switch to GoFood?');
    expect(wrapper.text()).toContain('Stay on Dine In');
    expect(wrapper.text()).toContain('Clear cart & switch to GoFood');
  });

  it('keeps the cart when the cashier stays on the channel', async () => {
    const wrapper = await mountHome();
    const cart = useCartStore();
    cart.add(product() as never, product().variants[0] as never);

    await wrapper.find('#pos-channel').setValue('2');
    const stay = wrapper.findAll('button').find((button) => button.text().includes('Stay on Dine In'));
    await stay!.trigger('click');

    expect(wrapper.text()).not.toContain('Switch to GoFood?');
    expect(cart.lines).toHaveLength(1);
  });

  it('clears the cart when the switch is confirmed', async () => {
    const wrapper = await mountHome();
    const cart = useCartStore();
    cart.add(product() as never, product().variants[0] as never);

    await wrapper.find('#pos-channel').setValue('2');
    const confirm = wrapper.findAll('button').find((button) => button.text().includes('Clear cart & switch to GoFood'));
    await confirm!.trigger('click');
    await flush();

    expect(cart.lines).toHaveLength(0);
  });
});
