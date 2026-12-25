import { describe, it, expect, beforeEach, vi } from 'vitest';
import { setActivePinia, createPinia } from 'pinia';
import { useModifierSimulationStore } from '../modifierSimulationStore';
import { modifierApi } from '@/features/catalog/modifiers/api/modifierApi';
import type { ModifierSimulation } from '@/features/catalog/modifiers/types/modifier';

vi.mock('@/features/catalog/modifiers/api/modifierApi', () => ({
  modifierApi: {
    getMaterials: vi.fn(),
    getUnits: vi.fn(),
    getProducts: vi.fn(),
    simulate: vi.fn(),
  },
}));

const makeSimulation = (overrides: Partial<ModifierSimulation> = {}): ModifierSimulation => ({
  product_id: 1,
  product_name: 'Latte',
  variant_id: 2,
  variant_sku: 'LAT-REG',
  variant_name: 'Regular',
  stock_mode: 'recipe',
  recipe_version: 3,
  outlet_code: 'OUTLET-01',
  selected_options: [],
  unavailable_options: [],
  components: [],
  summary: {
    cost_status: 'complete',
    margin_status: 'healthy',
    target_food_cost_percent: '35.00',
    total_hpp: '1000.00',
    known_hpp_subtotal: '1000.00',
    uncosted_materials: [],
    base_price: '20000.00',
    price_delta_total: '0.00',
    outlet_price: '20000.00',
    gross_margin: '19000.00',
    food_cost_percent: '5.00',
  },
  ...overrides,
});

describe('useModifierSimulationStore', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    vi.clearAllMocks();
  });

  it('simulate() stores the result', async () => {
    const store = useModifierSimulationStore();
    const simulation = makeSimulation();

    vi.mocked(modifierApi.simulate).mockResolvedValueOnce({ data: { data: simulation } } as never);

    const result = await store.simulate({ variant_id: 2, selected_option_ids: [1] });

    expect(modifierApi.simulate).toHaveBeenCalledWith({
      variant_id: 2,
      selected_option_ids: [1],
    });
    expect(result).toEqual(simulation);
    expect(store.result).toEqual(simulation);
    expect(store.isLoading).toBe(false);
  });

  it('simulate() keeps a 422 in validation errors', async () => {
    const store = useModifierSimulationStore();

    vi.mocked(modifierApi.simulate).mockRejectedValueOnce({
      response: {
        status: 422,
        data: { message: 'Invalid', errors: { selected_option_ids: ['Too many.'] } },
      },
    });

    await store.simulate({ variant_id: 2, selected_option_ids: [] });

    expect(store.validationErrors.selected_option_ids).toEqual(['Too many.']);
    expect(store.result).toBeNull();
    expect(store.isLoading).toBe(false);
  });

  it('fetchVariants() flattens product variants', async () => {
    const store = useModifierSimulationStore();

    vi.mocked(modifierApi.getProducts).mockResolvedValueOnce({
      data: {
        data: [
          { id: 1, name: 'Latte', variants: [{ id: 10, name: 'Regular', sku: 'LAT-REG' }] },
          { id: 2, name: 'Americano', variants: [{ id: 20, name: 'Large', sku: 'AME-L' }] },
        ],
      },
    } as never);

    await store.fetchVariants();

    expect(store.variants).toEqual([
      { id: 10, product_id: 1, product_name: 'Latte', name: 'Regular', sku: 'LAT-REG' },
      { id: 20, product_id: 2, product_name: 'Americano', name: 'Large', sku: 'AME-L' },
    ]);
  });

  it('fetchLookups() toggles loading state and loads materials and units', async () => {
    const store = useModifierSimulationStore();
    let resolveMaterials: ((value: { data: { data: unknown[] } }) => void) | undefined;
    const materialsPromise = new Promise<{ data: { data: unknown[] } }>((resolve) => {
      resolveMaterials = resolve;
    });

    vi.mocked(modifierApi.getMaterials).mockReturnValueOnce(materialsPromise as never);
    vi.mocked(modifierApi.getUnits).mockResolvedValueOnce({
      data: { data: [{ id: 1, code: 'G', name: 'Gram', dimension: 'mass', is_active: true }] },
    } as never);

    const pending = store.fetchLookups();

    expect(store.isLoadingLookups).toBe(true);
    expect(store.lookupError).toBeNull();

    resolveMaterials?.({
      data: {
        data: [{ id: 10, name: 'Sugar', sku: 'RM-SUGAR', base_unit_id: 1, is_active: true }],
      },
    });

    await expect(pending).resolves.toBe(true);
    expect(store.isLoadingLookups).toBe(false);
    expect(store.lookupError).toBeNull();
    expect(store.materials).toHaveLength(1);
    expect(store.units).toHaveLength(1);
  });

  it('fetchLookups() exposes lookupError and supports forced retry', async () => {
    const store = useModifierSimulationStore();

    vi.mocked(modifierApi.getMaterials).mockRejectedValueOnce(new Error('network down'));
    vi.mocked(modifierApi.getUnits).mockResolvedValueOnce({ data: { data: [] } } as never);

    await expect(store.fetchLookups()).resolves.toBe(false);
    expect(store.isLoadingLookups).toBe(false);
    expect(store.lookupError).toBeTruthy();

    vi.mocked(modifierApi.getMaterials).mockResolvedValueOnce({
      data: { data: [{ id: 10, name: 'Sugar', sku: 'RM-SUGAR', base_unit_id: 1, is_active: true }] },
    } as never);
    vi.mocked(modifierApi.getUnits).mockResolvedValueOnce({
      data: { data: [{ id: 1, code: 'G', name: 'Gram', dimension: 'mass', is_active: true }] },
    } as never);

    await expect(store.fetchLookups(true)).resolves.toBe(true);
    expect(store.lookupError).toBeNull();
    expect(store.materials).toHaveLength(1);
    expect(store.units).toHaveLength(1);
  });
});
