import { describe, it, expect, vi, beforeEach } from 'vitest';
import { ref, nextTick } from 'vue';
import { flushPromises } from '@vue/test-utils';
import { useMaterialUnits } from '../useMaterialUnits';
import { unitApi } from '@/features/inventory/units/api/unitApi';

vi.mock('@/features/inventory/units/api/unitApi', () => ({
  unitApi: {
    getMaterialUnits: vi.fn(),
  },
}));

const mockGetMaterialUnits = vi.mocked(unitApi.getMaterialUnits);

const unit = (overrides: Record<string, unknown> = {}) => ({
  id: 1,
  code: 'KG',
  name: 'Kilogram',
  dimension: 'mass',
  is_active: true,
  is_base_unit: false,
  is_default_purchase_unit: false,
  is_default_recipe_unit: false,
  factor_to_base: '1',
  ...overrides,
});

describe('useMaterialUnits', () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it('tidak memanggil API saat bahan belum dipilih', () => {
    const materialId = ref<number | ''>('');
    const { units } = useMaterialUnits(materialId);

    expect(mockGetMaterialUnits).not.toHaveBeenCalled();
    expect(units.value).toEqual([]);
  });

  it('memuat satuan valid saat bahan dipilih', async () => {
    mockGetMaterialUnits.mockResolvedValueOnce({
      data: { data: [unit({ id: 2, code: 'KARTON' }), unit({ is_base_unit: true })] },
    });

    const materialId = ref<number | ''>(5);
    const { units, baseUnit, findUnit } = useMaterialUnits(materialId);

    await flushPromises();

    expect(mockGetMaterialUnits).toHaveBeenCalledWith(5);
    expect(units.value).toHaveLength(2);
    expect(baseUnit.value?.code).toBe('KG');
    expect(findUnit(2)?.code).toBe('KARTON');
  });

  it('memilih default purchase unit untuk PURCHASE_IN, selain itu satuan dasar', async () => {
    mockGetMaterialUnits.mockResolvedValueOnce({
      data: {
        data: [
          unit({ id: 1, is_base_unit: true }),
          unit({ id: 2, code: 'KARTON', is_default_purchase_unit: true }),
        ],
      },
    });

    const materialId = ref<number | ''>(5);
    const { resolveDefaultUnitId } = useMaterialUnits(materialId);
    await flushPromises();

    expect(resolveDefaultUnitId('PURCHASE_IN')).toBe(2);
    expect(resolveDefaultUnitId('OUT')).toBe(1);
    expect(resolveDefaultUnitId('')).toBe(1);
  });

  it('mengabaikan respons lama saat bahan berganti cepat', async () => {
    let resolveFirst!: (value: unknown) => void;
    mockGetMaterialUnits
      .mockImplementationOnce(() => new Promise((resolve) => (resolveFirst = resolve)))
      .mockResolvedValueOnce({ data: { data: [unit({ id: 9, code: 'PCS' })] } });

    const materialId = ref<number | ''>(1);
    const { units } = useMaterialUnits(materialId);

    materialId.value = 2;
    await nextTick();
    await flushPromises();

    resolveFirst({ data: { data: [unit({ id: 1, code: 'KG' })] } });
    await flushPromises();

    expect(units.value.map((u) => u.code)).toEqual(['PCS']);
  });

  it('mengosongkan satuan dan mencatat error saat request gagal', async () => {
    mockGetMaterialUnits.mockRejectedValueOnce(new Error('Network down'));

    const materialId = ref<number | ''>(3);
    const { units, error } = useMaterialUnits(materialId);

    await flushPromises();

    expect(units.value).toEqual([]);
    expect(error.value).toContain('Network down');
  });
});
