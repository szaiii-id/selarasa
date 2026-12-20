import { describe, it, expect, beforeEach, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { reactive } from 'vue';
import ProductIndex from '../ProductIndex.vue';
import { catalogProductApi } from '@/features/catalog/products/api/catalogProductApi';
import { catalogCategoryApi } from '@/features/catalog/categories/api/catalogCategoryApi';
import type { Product, ProductVariant } from '@/features/catalog/products/types/product';

// ============================================================
// SHARED MOCK STATE
// ============================================================
const mockRole = { value: 'admin' as string };
const mockFilters = reactive({
  search: '',
  category_id: '',
  stock_mode: '',
  is_active: '',
  is_available: '',
  page: 1,
});
const mockApplyFilters = vi.fn();
const mockChangePage = vi.fn();

vi.mock('@/features/catalog/products/api/catalogProductApi', () => ({
  catalogProductApi: {
    getProducts: vi.fn(),
    getProductById: vi.fn(),
    createProduct: vi.fn(),
    updateProduct: vi.fn(),
    deleteProduct: vi.fn(),
    uploadProductImage: vi.fn(),
    deleteProductImage: vi.fn(),
    getVariants: vi.fn(),
    createVariant: vi.fn(),
    updateVariant: vi.fn(),
    deleteVariant: vi.fn(),
    updateOutletSettings: vi.fn(),
  },
}));

vi.mock('@/features/catalog/categories/api/catalogCategoryApi', () => ({
  catalogCategoryApi: {
    getCategories: vi.fn(),
    getCategoryById: vi.fn(),
    createCategory: vi.fn(),
    updateCategory: vi.fn(),
    deleteCategory: vi.fn(),
  },
}));

vi.mock('@/shared/composables/useTableFilters', () => ({
  useTableFilters: () => ({
    filters: mockFilters,
    applyFilters: mockApplyFilters,
    changePage: mockChangePage,
  }),
}));

vi.mock('@/shared/stores/authStore', () => ({
  useAuthStore: () => ({ user: { role: mockRole.value } }),
}));

const product = (overrides: Partial<Product> = {}): Product => ({
  id: 1,
  category_id: 3,
  category: {
    id: 3,
    parent_id: null,
    name: 'Food',
    slug: 'food',
    sort_order: 0,
    is_active: true,
    created_at: null,
    updated_at: null,
  },
  name: 'Nasi Goreng',
  sku: 'NASI-01',
  stock_mode: 'recipe',
  is_taxable: true,
  is_service_chargeable: true,
  is_active: true,
  effectively_available: true,
  sort_order: 0,
  description: null,
  image_url: null,
  created_at: null,
  updated_at: null,
  ...overrides,
});

const variant = (overrides: Partial<ProductVariant> = {}): ProductVariant => ({
  id: 10,
  product_id: 1,
  name: 'Default',
  sku: 'NASI-DEFAULT',
  default_price: '28000.00',
  is_default: true,
  is_active: true,
  effectively_available: true,
  outlet_settings: [],
  sort_order: 0,
  created_at: null,
  updated_at: null,
  ...overrides,
});

const mountPage = () =>
  mount(ProductIndex, {
    global: {
      stubs: {
        ProductPageHeader: true,
        ProductFilterBar: true,
        ProductTable: true,
        ProductPagination: true,
        ProductFormModal: true,
        VariantPanel: true,
        VariantFormModal: true,
        OutletSettingsModal: true,
        ConfirmModal: true,
        SuccessModal: true,
        Teleport: true,
        Transition: false,
      },
    },
  });

const submission = {
  payload: {
    category_id: 3,
    name: 'Nasi Goreng',
    sku: 'NASI-01',
    stock_mode: 'recipe' as const,
    is_taxable: true,
    is_service_chargeable: true,
    is_active: true,
    sort_order: 0,
    description: null,
    default_price: '28000.00',
  },
  imageFile: null,
  removeImage: false,
};

describe('ProductIndex.vue', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    vi.clearAllMocks();
    mockRole.value = 'admin';
    Object.assign(mockFilters, {
      search: '',
      category_id: '',
      stock_mode: '',
      is_active: '',
      is_available: '',
      page: 1,
    });

    vi.mocked(catalogProductApi.getProducts).mockResolvedValue({
      data: {
        data: [product()],
        meta: { current_page: 1, last_page: 1, per_page: 15, total: 1 },
      },
    } as never);
    vi.mocked(catalogProductApi.getVariants).mockResolvedValue({
      data: { data: [variant()] },
    } as never);
    vi.mocked(catalogProductApi.createProduct).mockResolvedValue({
      data: { data: { id: 2 } },
    } as never);
    vi.mocked(catalogProductApi.updateProduct).mockResolvedValue({
      data: { data: { id: 2 } },
    } as never);
    vi.mocked(catalogProductApi.deleteProduct).mockResolvedValue({} as never);
    vi.mocked(catalogProductApi.uploadProductImage).mockResolvedValue({
      data: { data: { image_url: null } },
    } as never);
    vi.mocked(catalogProductApi.deleteProductImage).mockResolvedValue({
      data: { data: { image_url: null } },
    } as never);
    vi.mocked(catalogProductApi.createVariant).mockResolvedValue({} as never);
    vi.mocked(catalogProductApi.updateVariant).mockResolvedValue({} as never);
    vi.mocked(catalogProductApi.deleteVariant).mockResolvedValue({} as never);
    vi.mocked(catalogProductApi.updateOutletSettings).mockResolvedValue({} as never);

    vi.mocked(catalogCategoryApi.getCategories).mockResolvedValue({
      data: { data: [] },
    } as never);
  });

  // =========================================================================
  // LIFECYCLE
  // =========================================================================
  it('loads the paginated list and the category options on mount', async () => {
    mountPage();
    await flushPromises();

    expect(catalogProductApi.getProducts).toHaveBeenCalledWith(
      expect.objectContaining({ per_page: 15, page: 1 }),
    );
    expect(catalogCategoryApi.getCategories).toHaveBeenCalledWith({ all: 'true' });
  });

  it('forwards active filters to the API', async () => {
    Object.assign(mockFilters, {
      search: 'nasi',
      category_id: '3',
      stock_mode: 'recipe',
      is_active: 'false',
      is_available: 'true',
    });
    mountPage();
    await flushPromises();

    expect(catalogProductApi.getProducts).toHaveBeenCalledWith(
      expect.objectContaining({
        search: 'nasi',
        category_id: 3,
        stock_mode: 'recipe',
        is_active: false,
        is_available: true,
      }),
    );
  });

  // =========================================================================
  // ROLE GATING
  // =========================================================================
  it('hides write controls for the inventory role', () => {
    mockRole.value = 'inventory';
    const wrapper = mountPage();

    expect(wrapper.findComponent({ name: 'ProductPageHeader' }).props('canWrite')).toBe(false);
    expect(wrapper.findComponent({ name: 'ProductTable' }).props('canWrite')).toBe(false);
    expect(wrapper.text()).toContain('read-only');
  });

  it('shows write controls for admin and manager', () => {
    for (const role of ['admin', 'manager']) {
      mockRole.value = role;
      const wrapper = mountPage();

      expect(wrapper.findComponent({ name: 'ProductPageHeader' }).props('canWrite')).toBe(true);
      expect(wrapper.text()).not.toContain('read-only');
    }
  });

  // =========================================================================
  // CREATE / UPDATE
  // =========================================================================
  it('creates through the form modal, then shows success and reloads', async () => {
    const wrapper = mountPage();
    await flushPromises();

    await wrapper.findComponent({ name: 'ProductPageHeader' }).vm.$emit('add');
    await wrapper.findComponent({ name: 'ProductFormModal' }).vm.$emit('submit', submission);
    await flushPromises();

    expect(catalogProductApi.createProduct).toHaveBeenCalledWith(submission.payload);
    expect(wrapper.findComponent({ name: 'SuccessModal' }).props('title')).toBe(
      'Product created',
    );
    expect(catalogProductApi.getProducts).toHaveBeenCalledTimes(2);
  });

  it('keeps a 409 conflict in the form modal', async () => {
    const message = 'Another request used the same variant SKU at the same time.';
    vi.mocked(catalogProductApi.createProduct).mockRejectedValueOnce({
      response: { status: 409, data: { message } },
    });

    const wrapper = mountPage();
    await flushPromises();

    await wrapper.findComponent({ name: 'ProductPageHeader' }).vm.$emit('add');
    await wrapper.findComponent({ name: 'ProductFormModal' }).vm.$emit('submit', submission);
    await flushPromises();

    expect(wrapper.findComponent({ name: 'ProductFormModal' }).props('generalError')).toBe(
      message,
    );
  });

  it('refreshes the open variant panel product after an edit', async () => {
    const wrapper = mountPage();
    await flushPromises();

    await wrapper.findComponent({ name: 'ProductTable' }).vm.$emit('variants', product());
    await flushPromises();

    vi.mocked(catalogProductApi.getProducts).mockResolvedValue({
      data: {
        data: [product({ name: 'Nasi Goreng Spesial', is_active: false })],
        meta: { current_page: 1, last_page: 1, per_page: 15, total: 1 },
      },
    } as never);

    await wrapper.findComponent({ name: 'ProductTable' }).vm.$emit('edit', product());
    await wrapper.findComponent({ name: 'ProductFormModal' }).vm.$emit('submit', {
      ...submission,
      payload: { ...submission.payload, name: 'Nasi Goreng Spesial', is_active: false },
    });
    await flushPromises();

    expect(wrapper.findComponent({ name: 'VariantPanel' }).props('product')).toMatchObject({
      id: 1,
      name: 'Nasi Goreng Spesial',
      is_active: false,
    });
  });

  // =========================================================================
  // VARIANTS
  // =========================================================================
  it('opens the variant panel and loads its variants', async () => {
    const wrapper = mountPage();
    await flushPromises();

    await wrapper.findComponent({ name: 'ProductTable' }).vm.$emit('variants', product());
    await flushPromises();

    expect(catalogProductApi.getVariants).toHaveBeenCalledWith(1);
    const panel = wrapper.findComponent({ name: 'VariantPanel' });
    expect(panel.exists()).toBe(true);
    expect(panel.props('product')).toMatchObject({ id: 1, name: 'Nasi Goreng' });
  });

  it('surfaces a 409 from moving the default flag', async () => {
    const message =
      'The default variant cannot be removed or deactivated. Transfer the default flag first.';
    vi.mocked(catalogProductApi.updateVariant).mockRejectedValueOnce({
      response: { status: 409, data: { message } },
    });

    const wrapper = mountPage();
    await flushPromises();

    await wrapper.findComponent({ name: 'ProductTable' }).vm.$emit('variants', product());
    await flushPromises();

    await wrapper.findComponent({ name: 'VariantPanel' }).vm.$emit('move-default', variant({ id: 11, is_default: false }));
    await flushPromises();

    expect(catalogProductApi.updateVariant).toHaveBeenCalledWith(1, 11, { is_default: true });
    expect(wrapper.findComponent({ name: 'VariantPanel' }).props('conflictMessage')).toBe(
      message,
    );
  });

  it('surfaces a 409 from deleting a variant', async () => {
    const message = 'An active product must keep at least one variant.';
    vi.mocked(catalogProductApi.deleteVariant).mockRejectedValueOnce({
      response: { status: 409, data: { message } },
    });

    const wrapper = mountPage();
    await flushPromises();

    await wrapper.findComponent({ name: 'ProductTable' }).vm.$emit('variants', product());
    await flushPromises();

    await wrapper.findComponent({ name: 'VariantPanel' }).vm.$emit('delete', variant({ id: 11 }));
    await wrapper.findAllComponents({ name: 'ConfirmModal' })[1]!.vm.$emit('confirm');
    await flushPromises();

    expect(catalogProductApi.deleteVariant).toHaveBeenCalledWith(1, 11);
    expect(wrapper.findComponent({ name: 'VariantPanel' }).props('conflictMessage')).toBe(
      message,
    );
  });

  // =========================================================================
  // OUTLET SETTINGS
  // =========================================================================
  it('opens outlet settings from the variant panel and saves through the API', async () => {
    const wrapper = mountPage();
    await flushPromises();

    await wrapper.findComponent({ name: 'ProductTable' }).vm.$emit('variants', product());
    await flushPromises();

    await wrapper
      .findComponent({ name: 'VariantPanel' })
      .vm.$emit('outlet-settings', variant({ id: 11, outlet_settings: [] }));
    await flushPromises();

    const modal = wrapper.findComponent({ name: 'OutletSettingsModal' });
    expect(modal.props('variant')).toMatchObject({ id: 11 });
    expect(modal.props('product')).toMatchObject({ id: 1 });

    await modal.vm.$emit('submit', {
      price: '31000.00',
      is_available: true,
      unavailable_reason: null,
    });
    await flushPromises();

    expect(catalogProductApi.updateOutletSettings).toHaveBeenCalledWith(11, {
      price: '31000.00',
      is_available: true,
      unavailable_reason: null,
    });
    expect(wrapper.findComponent({ name: 'SuccessModal' }).props('title')).toBe(
      'Outlet settings saved',
    );
    expect(catalogProductApi.getVariants).toHaveBeenCalledTimes(2);
  });

  it('keeps outlet settings 422 errors in the modal', async () => {
    const errors = { price: ['The price must be a positive amount with at most two decimals.'] };
    vi.mocked(catalogProductApi.updateOutletSettings).mockRejectedValueOnce({
      response: { status: 422, data: { errors } },
    });

    const wrapper = mountPage();
    await flushPromises();

    await wrapper.findComponent({ name: 'ProductTable' }).vm.$emit('variants', product());
    await flushPromises();
    await wrapper.findComponent({ name: 'VariantPanel' }).vm.$emit('outlet-settings', variant({ id: 11 }));
    await flushPromises();

    const modal = wrapper.findComponent({ name: 'OutletSettingsModal' });
    await modal.vm.$emit('submit', {
      price: '10.999',
      is_available: true,
      unavailable_reason: null,
    });
    await flushPromises();

    expect(modal.props('errors')).toEqual(errors);
    expect(modal.props('generalError')).toBeNull();
  });

  it('surfaces a 403 from outlet settings as a general error', async () => {
    const message = 'This action is unauthorized.';
    vi.mocked(catalogProductApi.updateOutletSettings).mockRejectedValueOnce({
      response: { status: 403, data: { message } },
    });

    const wrapper = mountPage();
    await flushPromises();

    await wrapper.findComponent({ name: 'ProductTable' }).vm.$emit('variants', product());
    await flushPromises();
    await wrapper.findComponent({ name: 'VariantPanel' }).vm.$emit('outlet-settings', variant({ id: 11 }));
    await flushPromises();

    const modal = wrapper.findComponent({ name: 'OutletSettingsModal' });
    await modal.vm.$emit('submit', {
      price: '31000.00',
      is_available: true,
      unavailable_reason: null,
    });
    await flushPromises();

    expect(modal.props('generalError')).toBe(message);
  });

  // =========================================================================
  // DELETE PRODUCT + 409
  // =========================================================================
  it('surfaces a backend 409 after a failed product delete', async () => {
    const message = 'This product still has sale history.';
    vi.mocked(catalogProductApi.deleteProduct).mockRejectedValueOnce({
      response: { status: 409, data: { message } },
    });

    const wrapper = mountPage();
    await flushPromises();

    await wrapper.findComponent({ name: 'ProductTable' }).vm.$emit('delete', product());
    await flushPromises();
    await wrapper.findComponent({ name: 'ConfirmModal' }).vm.$emit('confirm');
    await flushPromises();

    const alert = wrapper.find('[role="alert"]');
    expect(alert.exists()).toBe(true);
    expect(alert.text()).toContain(message);
  });

  it('deletes successfully and reloads', async () => {
    const wrapper = mountPage();
    await flushPromises();

    await wrapper.findComponent({ name: 'ProductTable' }).vm.$emit('delete', product());
    await wrapper.findComponent({ name: 'ConfirmModal' }).vm.$emit('confirm');
    await flushPromises();

    expect(catalogProductApi.deleteProduct).toHaveBeenCalledWith(1);
    expect(wrapper.findComponent({ name: 'SuccessModal' }).props('title')).toBe(
      'Product deleted',
    );
  });

  // =========================================================================
  // PAGINATION
  // =========================================================================
  it('delegates pagination to the filter composable', async () => {
    vi.mocked(catalogProductApi.getProducts).mockResolvedValue({
      data: {
        data: [product()],
        meta: { current_page: 2, last_page: 5, per_page: 15, total: 50 },
      },
    } as never);

    const wrapper = mountPage();
    await flushPromises();

    await wrapper.findComponent({ name: 'ProductPagination' }).vm.$emit('prev');
    await wrapper.findComponent({ name: 'ProductPagination' }).vm.$emit('next');

    expect(mockChangePage).toHaveBeenCalledWith(1);
    expect(mockChangePage).toHaveBeenCalledWith(3);
  });
});
