import { describe, it, expect, beforeEach, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import { ref, computed } from 'vue';
import UnitIndex from '../UnitIndex.vue';
import type { Unit, UnitConversion } from '@/features/inventory/units/types/unit';
import type { MaterialOption } from '@/features/inventory/materials/composables/useMaterialOptions';

// ============================================================
// MOCK UNIT STORE
// ============================================================
const mockUnits = ref<Unit[]>([]);
const mockGlobalConversions = ref<UnitConversion[]>([]);
const mockIngredientConversions = ref<UnitConversion[]>([]);
const mockMaterialUnits = ref<unknown[]>([]);
const mockIsLoading = ref(false);
const mockErrorMessage = ref<string | null>(null);
const mockValidationErrors = ref<Record<string, string[]>>({});
const mockAffectedVariants = ref<unknown[]>([]);

const mockFetchUnits = vi.fn();
const mockFetchGlobalConversions = vi.fn();
const mockFetchIngredientConversions = vi.fn();
const mockFetchMaterialContext = vi.fn();
const mockClearMaterialContext = vi.fn();
const mockClearErrors = vi.fn();
const mockCreateUnit = vi.fn();
const mockUpdateUnit = vi.fn();
const mockDeleteUnit = vi.fn();
const mockCreateConversion = vi.fn();
const mockUpdateConversion = vi.fn();
const mockDeleteConversion = vi.fn();

vi.mock('@/features/inventory/units/stores/unitStore', () => ({
  useUnitStore: vi.fn(() => ({
    units: mockUnits,
    globalConversions: mockGlobalConversions,
    ingredientConversions: mockIngredientConversions,
    materialUnits: mockMaterialUnits,
    materialHasMovements: ref(false),
    isLoading: mockIsLoading,
    errorMessage: mockErrorMessage,
    validationErrors: mockValidationErrors,
    affectedVariants: mockAffectedVariants,
    baseUnitId: computed(() => null),
    activeUnits: computed(() => mockUnits.value),
    unitById: computed(() => new Map()),
    fetchUnits: mockFetchUnits,
    fetchGlobalConversions: mockFetchGlobalConversions,
    fetchIngredientConversions: mockFetchIngredientConversions,
    fetchMaterialContext: mockFetchMaterialContext,
    clearMaterialContext: mockClearMaterialContext,
    clearErrors: mockClearErrors,
    createUnit: mockCreateUnit,
    updateUnit: mockUpdateUnit,
    deleteUnit: mockDeleteUnit,
    createConversion: mockCreateConversion,
    updateConversion: mockUpdateConversion,
    deleteConversion: mockDeleteConversion,
  })),
}));

// ============================================================
// MOCK MATERIAL OPTIONS
// ============================================================
const mockMaterialOptions = ref<MaterialOption[]>([
  {
    value: 5,
    label: 'Gula Aren',
    sku: 'RM-0005-GLA',
    unit: 'kg',
    currentStock: 10,
    minimumStock: 2,
    isLowStock: false,
    isActive: true,
  },
]);
const mockLoadMaterialOptions = vi.fn();

vi.mock('@/features/inventory/materials/composables/useMaterialOptions', () => ({
  useMaterialOptions: vi.fn(() => ({
    options: mockMaterialOptions,
    load: mockLoadMaterialOptions,
  })),
}));

// ============================================================
// MOCK ROUTER
// ============================================================
const mockRouterReplace = vi.fn(() => Promise.resolve());

vi.mock('vue-router', () => ({
  useRoute: () => ({ query: {} }),
  useRouter: () => ({ replace: mockRouterReplace }),
}));

// ============================================================
// FIXTURES
// ============================================================
const unit = (overrides: Partial<Unit> = {}): Unit => ({
  id: 1,
  code: 'KARTON',
  name: 'Karton',
  dimension: 'packaging',
  is_active: true,
  created_at: null,
  updated_at: null,
  ...overrides,
});

const conversion = (overrides: Partial<UnitConversion> = {}): UnitConversion => ({
  id: 1,
  ingredient_id: null,
  scope: 'global',
  from_unit_id: 1,
  to_unit_id: 2,
  multiplier: '12.0000',
  is_active: true,
  created_at: null,
  updated_at: null,
  ...overrides,
});

const flush = () => new Promise((resolve) => setTimeout(resolve, 0));

describe('UnitIndex.vue (page integration)', () => {
  const createWrapper = () =>
    mount(UnitIndex, {
      global: {
        stubs: {
          UnitTabs: true,
          UnitTable: true,
          UnitFormModal: true,
          ConversionTable: true,
          ConversionFormModal: true,
          ConfirmModal: true,
          SuccessModal: true,
        },
      },
    });

  beforeEach(() => {
    vi.clearAllMocks();

    mockUnits.value = [unit(), unit({ id: 2, code: 'KOTAK', name: 'Kotak' })];
    mockGlobalConversions.value = [conversion()];
    mockIngredientConversions.value = [];
    mockMaterialUnits.value = [];
    mockIsLoading.value = false;
    mockErrorMessage.value = null;
    mockValidationErrors.value = {};

    mockFetchUnits.mockResolvedValue(undefined);
    mockFetchGlobalConversions.mockResolvedValue(undefined);
    mockFetchIngredientConversions.mockResolvedValue(undefined);
    mockFetchMaterialContext.mockResolvedValue(undefined);
    mockLoadMaterialOptions.mockResolvedValue(undefined);
    mockDeleteUnit.mockResolvedValue(true);
  });

  // =========================================================================
  // LIFECYCLE
  // =========================================================================
  describe('Lifecycle', () => {
    it('[Happy Path] memuat satuan, konversi global, dan opsi bahan saat mount', () => {
      createWrapper();

      expect(mockFetchUnits).toHaveBeenCalledWith({ all: 'true' });
      expect(mockFetchGlobalConversions).toHaveBeenCalledTimes(1);
      expect(mockLoadMaterialOptions).toHaveBeenCalledTimes(1);
    });
  });

  // =========================================================================
  // TABS
  // =========================================================================
  describe('Tabs', () => {
    it('[Happy Path] tab default adalah Satuan Global', () => {
      const wrapper = createWrapper();

      expect(wrapper.findComponent({ name: 'UnitTabs' }).props('modelValue')).toBe('units');
    });

    it('[Happy Path] pindah tab mengubah label tombol tambah', async () => {
      const wrapper = createWrapper();
      const tabs = wrapper.findComponent({ name: 'UnitTabs' });

      await tabs.vm.$emit('update:modelValue', 'global');
      await wrapper.vm.$nextTick();

      expect(wrapper.text()).toContain('Tambah Konversi');
    });

    it('[Happy Path] tab per bahan memuat konversi bahan setelah material dipilih', async () => {
      const wrapper = createWrapper();

      await wrapper.find('#conversion-material').setValue('5');
      await flush();

      expect(mockFetchIngredientConversions).toHaveBeenCalledWith(5);
      expect(mockFetchMaterialContext).toHaveBeenCalledWith(5);
    });

    it('[Negative Path] tombol tambah konversi disabled di tab bahan tanpa material', async () => {
      const wrapper = createWrapper();
      const tabs = wrapper.findComponent({ name: 'UnitTabs' });

      await tabs.vm.$emit('update:modelValue', 'ingredient');
      await wrapper.vm.$nextTick();

      const addButton = wrapper.findAll('button').find((button) => button.text().includes('Tambah Konversi'));
      expect(addButton?.attributes('disabled')).toBeDefined();
    });
  });

  // =========================================================================
  // FILTER SATUAN
  // =========================================================================
  describe('Unit filter', () => {
    it('[Happy Path] pencarian menyaring tabel satuan', async () => {
      const wrapper = createWrapper();

      await wrapper.find('#unit-search').setValue('karton');

      const table = wrapper.findComponent({ name: 'UnitTable' });
      expect(table.props('units')).toHaveLength(1);
      expect(table.props('units')[0].code).toBe('KARTON');
    });

    it('[Happy Path] filter dimensi menyaring tabel satuan', async () => {
      const wrapper = createWrapper();

      await wrapper.find('#unit-dimension').setValue('packaging');

      expect(wrapper.findComponent({ name: 'UnitTable' }).props('units')).toHaveLength(2);
    });
  });

  // =========================================================================
  // ERROR BANNER
  // =========================================================================
  describe('Error banner', () => {
    it('[Happy Path] menampilkan error dari store dan bisa ditutup', async () => {
      mockErrorMessage.value = 'Unit is in use.';
      const wrapper = createWrapper();

      expect(wrapper.find('[role="alert"]').text()).toContain('Unit is in use.');

      await wrapper.find('[role="alert"] button').trigger('click');

      expect(mockClearErrors).toHaveBeenCalled();
    });
  });

  // =========================================================================
  // DELETE FLOW
  // =========================================================================
  describe('Delete flow', () => {
    it('[Happy Path] hapus satuan membuka konfirmasi lalu memanggil store', async () => {
      const wrapper = createWrapper();
      const material = unit();

      await wrapper.findComponent({ name: 'UnitTable' }).vm.$emit('delete', material);
      await wrapper.vm.$nextTick();

      const confirm = wrapper.findComponent({ name: 'ConfirmModal' });
      expect(confirm.props('title')).toBe('Hapus Satuan?');
      expect(confirm.props('message')).toContain('KARTON');

      await confirm.vm.$emit('confirm');
      await flush();

      expect(mockDeleteUnit).toHaveBeenCalledWith(material.id);
    });
  });

  // =========================================================================
  // ADD CONVERSION
  // =========================================================================
  describe('Add conversion', () => {
    it('[Happy Path] membuka form konversi global', async () => {
      const wrapper = createWrapper();
      const tabs = wrapper.findComponent({ name: 'UnitTabs' });

      await tabs.vm.$emit('update:modelValue', 'global');
      await wrapper.vm.$nextTick();

      const addButton = wrapper.findAll('button').find((button) => button.text().includes('Tambah Konversi'));
      await addButton!.trigger('click');
      await wrapper.vm.$nextTick();

      const form = wrapper.findComponent({ name: 'ConversionFormModal' });
      expect(form.props('isOpen')).toBe(true);
      expect(form.props('scope')).toBe('global');
    });
  });
});
