import { describe, it, expect, beforeEach, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { reactive } from 'vue';
import CategoryIndex from '../CategoryIndex.vue';
import { catalogCategoryApi } from '@/features/catalog/categories/api/catalogCategoryApi';
import type { ProductCategory } from '@/features/catalog/categories/types/productCategory';

// ============================================================
// SHARED MOCK STATE
// ============================================================
const mockRole = { value: 'admin' as string };
const mockFilters = reactive({ search: '', parent_id: '', is_active: '', page: 1 });
const mockApplyFilters = vi.fn();
const mockChangePage = vi.fn();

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

const row = (overrides: Partial<ProductCategory> = {}): ProductCategory => ({
  id: 1,
  parent_id: null,
  name: 'Food',
  slug: 'food',
  sort_order: 0,
  is_active: true,
  created_at: null,
  updated_at: null,
  ...overrides,
});

const mountPage = () =>
  mount(CategoryIndex, {
    global: {
      stubs: {
        CategoryPageHeader: true,
        CategoryFilterBar: true,
        CategoryTable: true,
        CategoryPagination: true,
        CategoryFormModal: true,
        ConfirmModal: true,
        SuccessModal: true,
        Teleport: true,
        Transition: false,
      },
    },
  });

describe('CategoryIndex.vue', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    vi.clearAllMocks();
    mockRole.value = 'admin';
    Object.assign(mockFilters, { search: '', parent_id: '', is_active: '', page: 1 });

    vi.mocked(catalogCategoryApi.getCategories).mockResolvedValue({
      data: {
        data: [row()],
        meta: { current_page: 1, last_page: 1, per_page: 15, total: 1 },
      },
    } as unknown as never);
    vi.mocked(catalogCategoryApi.createCategory).mockResolvedValue({
      data: { data: row({ id: 2, name: 'Drink' }) },
    } as unknown as never);
    vi.mocked(catalogCategoryApi.updateCategory).mockResolvedValue({} as unknown as never);
    vi.mocked(catalogCategoryApi.deleteCategory).mockResolvedValue({} as unknown as never);
  });

  // =========================================================================
  // LIFECYCLE
  // =========================================================================
  it('loads the paginated list and the dropdown options on mount', async () => {
    mountPage();
    await flushPromises();

    expect(catalogCategoryApi.getCategories).toHaveBeenCalledWith(
      expect.objectContaining({ per_page: 15, page: 1 }),
    );
    expect(catalogCategoryApi.getCategories).toHaveBeenCalledWith({ all: 'true' });
  });

  it('forwards active filters to the API', async () => {
    Object.assign(mockFilters, { search: 'coffee', parent_id: '2', is_active: 'false' });
    mountPage();
    await flushPromises();

    expect(catalogCategoryApi.getCategories).toHaveBeenCalledWith(
      expect.objectContaining({
        search: 'coffee',
        parent_id: 2,
        is_active: false,
      }),
    );
  });

  // =========================================================================
  // ROLE GATING
  // =========================================================================
  it('hides write controls for the inventory role', () => {
    mockRole.value = 'inventory';
    const wrapper = mountPage();

    expect(wrapper.findComponent({ name: 'CategoryPageHeader' }).props('canWrite')).toBe(false);
    expect(wrapper.findComponent({ name: 'CategoryTable' }).props('canWrite')).toBe(false);
  });

  it('shows the read-only notice only for inventory', () => {
    mockRole.value = 'inventory';
    const inventory = mountPage();
    expect(inventory.text()).toContain('read-only');

    mockRole.value = 'admin';
    const admin = mountPage();
    expect(admin.text()).not.toContain('read-only');
  });

  // =========================================================================
  // CREATE / UPDATE
  // =========================================================================
  it('creates through the form modal, then shows success and reloads', async () => {
    const wrapper = mountPage();
    await flushPromises();

    await wrapper.findComponent({ name: 'CategoryPageHeader' }).vm.$emit('add');
    await wrapper.findComponent({ name: 'CategoryFormModal' }).vm.$emit('submit', {
      name: 'Drink',
      parent_id: null,
      sort_order: 0,
      is_active: true,
    });
    await flushPromises();

    expect(catalogCategoryApi.createCategory).toHaveBeenCalledWith({
      name: 'Drink',
      parent_id: null,
      sort_order: 0,
      is_active: true,
    });
    expect(wrapper.findComponent({ name: 'SuccessModal' }).props('title')).toBe(
      'Category created',
    );
    expect(catalogCategoryApi.getCategories).toHaveBeenCalledTimes(4); // list + all + reload both
  });

  it('updates when the form was opened for a row', async () => {
    const wrapper = mountPage();
    await flushPromises();

    await wrapper
      .findComponent({ name: 'CategoryTable' })
      .vm.$emit('edit', row({ id: 7, name: 'Old' }));
    await wrapper.findComponent({ name: 'CategoryFormModal' }).vm.$emit('submit', {
      name: 'New',
      parent_id: null,
      sort_order: 2,
      is_active: false,
    });
    await flushPromises();

    expect(catalogCategoryApi.updateCategory).toHaveBeenCalledWith(7, {
      name: 'New',
      parent_id: null,
      sort_order: 2,
      is_active: false,
    });
    expect(wrapper.findComponent({ name: 'SuccessModal' }).props('title')).toBe(
      'Category updated',
    );
  });

  // =========================================================================
  // DELETE + 409
  // =========================================================================
  it('surfaces a backend 409 after a failed delete', async () => {
    const message = 'Category Food still has subcategories. Move or delete them first.';
    vi.mocked(catalogCategoryApi.deleteCategory).mockRejectedValueOnce({
      response: { status: 409, data: { message } },
    });

    const wrapper = mountPage();
    await flushPromises();

    await wrapper.findComponent({ name: 'CategoryTable' }).vm.$emit('delete', row());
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

    await wrapper.findComponent({ name: 'CategoryTable' }).vm.$emit('delete', row());
    await wrapper.findComponent({ name: 'ConfirmModal' }).vm.$emit('confirm');
    await flushPromises();

    expect(catalogCategoryApi.deleteCategory).toHaveBeenCalledWith(1);
    expect(wrapper.findComponent({ name: 'SuccessModal' }).props('title')).toBe(
      'Category deleted',
    );
  });

  // =========================================================================
  // PAGINATION
  // =========================================================================
  it('delegates pagination to the filter composable', async () => {
    vi.mocked(catalogCategoryApi.getCategories).mockResolvedValue({
      data: {
        data: [row()],
        meta: { current_page: 2, last_page: 5, per_page: 15, total: 50 },
      },
    } as unknown as never);

    const wrapper = mountPage();
    await flushPromises();

    await wrapper.findComponent({ name: 'CategoryPagination' }).vm.$emit('prev');
    await wrapper.findComponent({ name: 'CategoryPagination' }).vm.$emit('next');

    expect(mockChangePage).toHaveBeenCalledWith(1);
    expect(mockChangePage).toHaveBeenCalledWith(3);
  });
});
