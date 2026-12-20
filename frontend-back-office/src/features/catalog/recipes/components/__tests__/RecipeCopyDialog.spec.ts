import { describe, it, expect, beforeEach, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import RecipeCopyDialog from '../RecipeCopyDialog.vue';
import { recipeApi } from '../../api/recipeApi';
import type { RecipeOverviewRow } from '../../types/recipe';

vi.mock('../../api/recipeApi', () => ({
  recipeApi: { getOverview: vi.fn() },
}));

const makeRow = (overrides: Partial<RecipeOverviewRow> = {}): RecipeOverviewRow => ({
  product_id: 1,
  product_name: 'Nasi Goreng',
  product_sku: 'NASI-01',
  category_id: 2,
  category_name: 'Makanan',
  variant_id: 11,
  variant_sku: 'NASI-01-REG',
  variant_name: 'Regular',
  is_active: true,
  stock_mode: 'recipe',
  recipe_version: 2,
  has_recipe: true,
  items: [],
  ...overrides,
});

const oneItem = [{ raw_material_id: 1 } as never];

const rows: RecipeOverviewRow[] = [
  makeRow({ variant_id: 10, product_name: 'Varian Saat Ini' }),
  makeRow({ variant_id: 11, product_name: 'Nasi Goreng', variant_name: 'Spesial', items: oneItem }),
  makeRow({ variant_id: 12, product_name: 'Mie Ayam', stock_mode: 'direct', items: [...oneItem, ...oneItem] }),
  makeRow({ variant_id: 13, product_name: 'Es Teh', stock_mode: 'none', items: oneItem }),
  makeRow({ variant_id: 14, product_name: 'Kopi', items: [] }),
];

const mountDialog = (props: Record<string, unknown> = {}) =>
  mount(RecipeCopyDialog, {
    props: {
      isOpen: true,
      currentVariantId: 10,
      targetStockMode: 'recipe',
      isCopying: false,
      errorMessage: null,
      validationErrors: {},
      ...props,
    },
    global: { stubs: { Teleport: true } },
  });

describe('RecipeCopyDialog.vue', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    vi.mocked(recipeApi.getOverview).mockResolvedValue({ data: { data: rows } } as never);
  });

  it('loads the source variants and hides the current one', async () => {
    const wrapper = mountDialog();
    await flushPromises();

    expect(recipeApi.getOverview).toHaveBeenCalledWith(
      expect.objectContaining({ has_recipe: true, is_active: true, per_page: 50 }),
    );
    expect(wrapper.text()).toContain('Nasi Goreng · Spesial');
    expect(wrapper.text()).not.toContain('Varian Saat Ini');
  });

  it('does not load anything while closed', async () => {
    mountDialog({ isOpen: false });
    await flushPromises();

    expect(recipeApi.getOverview).not.toHaveBeenCalled();
  });

  it('disables sources that cannot be copied onto the target', async () => {
    const wrapper = mountDialog({ targetStockMode: 'direct' });
    await flushPromises();

    const radios = wrapper.findAll('input[type="radio"]');
    // 11 has one line (valid), 12 has two (invalid for direct), 13/14 have none.
    expect(radios[0]!.attributes('disabled')).toBeUndefined();
    expect(radios[1]!.attributes('disabled')).toBeDefined();
    expect(radios[2]!.attributes('disabled')).toBeDefined();
    expect(radios[3]!.attributes('disabled')).toBeDefined();
    expect(wrapper.text()).toContain('Target butuh tepat 1 baris');
  });

  it('emits the selected source variant', async () => {
    const wrapper = mountDialog();
    await flushPromises();

    await wrapper.findAll('input[type="radio"]')[0]!.setValue(true);

    const submit = wrapper.findAll('button').find((button) => button.text().includes('Salin Resep'));
    expect(submit!.attributes('disabled')).toBeUndefined();

    await submit!.trigger('click');
    expect(wrapper.emitted('copy')?.[0]).toEqual([11]);
  });

  it('keeps the copy action disabled without a selection', async () => {
    const wrapper = mountDialog();
    await flushPromises();

    const submit = wrapper.findAll('button').find((button) => button.text().includes('Salin Resep'));
    expect(submit!.attributes('disabled')).toBeDefined();
  });

  it('renders the API and field errors', async () => {
    const wrapper = mountDialog({
      errorMessage: 'Resep telah diubah oleh pengguna lain.',
      validationErrors: { source_variant_id: ['Varian sumber tidak punya bahan.'] },
    });
    await flushPromises();

    expect(wrapper.text()).toContain('Resep telah diubah oleh pengguna lain.');
    expect(wrapper.text()).toContain('Varian sumber tidak punya bahan.');
  });

  it('shows the copying state and blocks closing', async () => {
    const wrapper = mountDialog({ isCopying: true });
    await flushPromises();

    const submit = wrapper.findAll('button').find((button) => button.text().includes('Menyalin'));
    expect(submit!.attributes('disabled')).toBeDefined();

    const cancel = wrapper.findAll('button').find((button) => button.text() === 'Batal');
    expect(cancel!.attributes('disabled')).toBeDefined();
  });
});
